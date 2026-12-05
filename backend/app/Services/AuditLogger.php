<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Journal d'audit chaine (append-only). Interface stable : `record()` ; enrichie en Phase 5.
 *
 * Chainage : hash = SHA256(prev_hash || JSON canonique du contenu). Le calcul se fait sous
 * `pg_advisory_xact_lock` dans la transaction de l'appelant (ou la sienne s'il n'y en a pas) :
 * le verrou est tenu jusqu'au COMMIT, donc deux ecritures concurrentes ne peuvent pas lire le meme
 * `prev_hash` (la contrainte UNIQUE NULLS NOT DISTINCT refuserait la fourche de toute facon).
 * A appeler en fin d'operation : le verrou serialise toutes les ecritures d'audit jusqu'au COMMIT.
 */
class AuditLogger
{
    /** Cle du verrou consultatif (constante arbitraire propre a l'audit). */
    private const LOCK_KEY = 7_204_001_001;

    /**
     * @param  array<string, mixed>  $metadata  Jamais de secret ni de donnee personnelle brute.
     */
    public function record(
        string $action,
        ?string $actorUserId = null,
        ?string $subjectType = null,
        ?string $subjectId = null,
        array $metadata = [],
        ?Request $request = null,
    ): AuditLog {
        $request ??= request();
        $ip = $request->ip();
        $userAgent = $request->userAgent();
        $userAgent = $userAgent === null ? null : mb_substr($userAgent, 0, 255);

        return DB::transaction(function () use ($action, $actorUserId, $subjectType, $subjectId, $metadata, $ip, $userAgent) {
            DB::selectOne('SELECT pg_advisory_xact_lock(?)', [self::LOCK_KEY]);

            $prevHash = DB::table('audit_logs')->orderByDesc('id')->value('hash');
            $occurredAt = Carbon::now('UTC')->startOfSecond();

            $hash = self::computeHash($prevHash, [
                'occurred_at' => $occurredAt->format('Y-m-d\TH:i:s\Z'),
                'actor_user_id' => $actorUserId,
                'action' => $action,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'ip' => $ip,
                'user_agent' => $userAgent,
                'metadata' => $metadata === [] ? null : $metadata,
            ]);

            $log = new AuditLog;
            $log->forceFill([
                'occurred_at' => $occurredAt,
                'actor_user_id' => $actorUserId,
                'action' => $action,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'ip' => $ip,
                'user_agent' => $userAgent,
                'metadata' => $metadata === [] ? null : $metadata,
                'prev_hash' => $prevHash,
                'hash' => $hash,
            ])->save();

            return $log;
        });
    }

    /**
     * Hash d'une ligne : SHA256(prev_hash || JSON canonique). Cles triees recursivement
     * (jsonb ne conserve pas l'ordre des cles), reutilisable par une future commande `audit:verify`.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function computeHash(?string $prevHash, array $payload): string
    {
        return hash('sha256', ($prevHash ?? '').self::canonicalJson($payload));
    }

    private static function canonicalJson(mixed $value): string
    {
        return json_encode(self::sortKeys($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::sortKeys(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
