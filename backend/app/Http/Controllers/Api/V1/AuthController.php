<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\Profile;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /** Echecs consecutifs avant verrouillage, et duree du verrouillage (minutes). */
    public const MAX_FAILED_ATTEMPTS = 10;

    public const LOCK_MINUTES = 15;

    /**
     * Hash Argon2id constant (memory 65536, time 4, threads 1 : config/hashing.php) d'un secret jete.
     * Evalue pour un e-mail inconnu ou un compte verrouille : meme cout qu'un vrai mot de passe, sans recalcul.
     * Un test verifie que ses parametres suivent la configuration.
     */
    public const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$RnlqZlhaeW5CaVVuUDhZQw$yl65bbWah+kJwVMcwbNXAKELYIQ0zKfH2PY0flMLFNw';

    public function __construct(private readonly AuditLogger $audit) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        // Sans session (requete hors origine du front) : refuser avant tout effet d'ecriture.
        abort_unless($request->hasSession(), 400, __('Requête invalide.'));

        $data = $request->validated();

        $user = null;
        try {
            if (! User::where('email', $data['email'])->exists()) {
                $user = DB::transaction(function () use ($data, $request) {
                    $user = new User;
                    $user->fill(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
                    $user->save();
                    $user->profile()->save(new Profile);

                    $this->audit->record('auth.registered', $user->id, 'user', $user->id, [], $request);

                    return $user;
                });
            }
        } catch (UniqueConstraintViolationException) {
            // Course entre deux inscriptions : meme traitement que l'e-mail deja connu.
        }

        if ($user === null) {
            // Meme temps de calcul (hash) et meme forme d'erreur que les autres 422 : pas d'oracle d'existence
            // sur le message. (Le 422 vs 201 reste observable sans verification d'e-mail, hors MVP : voir rapport.)
            Hash::make($data['password']);
            throw ValidationException::withMessages(['email' => [__('Inscription impossible avec ces informations.')]]);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['user' => (new UserResource($user))->resolve($request)], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        abort_unless($request->hasSession(), 400, __('Requête invalide.'));

        $email = $request->validated('email');
        $password = $request->validated('password');

        // Verdict calcule dans une transaction (verrou de ligne), exceptions levees APRES le COMMIT
        // pour ne pas annuler le compteur d'echecs ni l'audit.
        [$verdict, $user] = DB::transaction(function () use ($email, $password, $request) {
            $user = User::where('email', $email)->lockForUpdate()->first();

            if ($user && $user->status === 'locked' && $user->locked_until !== null && $user->locked_until->isPast()) {
                $user->forceFill(['status' => 'active', 'failed_login_attempts' => 0, 'locked_until' => null])->save();
            }

            // Compte verrouille : le vrai mot de passe n'est jamais evalue (hash constant, temps comparable)
            // et la reponse est identique a celle d'identifiants faux : le verrouillage ne revele rien.
            $locked = $user !== null && $user->status === 'locked';

            // Hash::check toujours execute (hash constant si e-mail inconnu ou compte verrouille).
            $valid = Hash::check($password, $user !== null && ! $locked ? $user->password : self::DUMMY_HASH);

            if ($user === null || $locked || ! $valid) {
                $this->registerFailure($user, $email, $request, $locked);

                return ['invalid', null];
            }

            $user->forceFill(['failed_login_attempts' => 0, 'locked_until' => null, 'last_login_at' => now()]);
            if (Hash::needsRehash($user->password)) {
                $user->password = $password;
            }
            $user->save();
            $this->audit->record('auth.login_succeeded', $user->id, 'user', $user->id, [], $request);

            return ['ok', $user];
        });

        if ($verdict === 'invalid') {
            throw ValidationException::withMessages(['email' => [__('Identifiants invalides ou compte temporairement verrouillé.')]]);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['user' => (new UserResource($user))->resolve($request)]);
    }

    public function logout(Request $request): Response
    {
        $user = $request->user();
        $this->audit->record('auth.logout', $user->id, 'user', $user->id, [], $request);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    private function registerFailure(?User $user, string $email, Request $request, bool $locked): void
    {
        $metadata = ['email_hmac' => hash_hmac('sha256', $email, (string) config('app.key'))];

        if ($user && $locked) {
            // Pendant le verrouillage : pas d'incrementation (le compteur ne deborde pas, la duree n'est pas
            // prolongee par un tiers). Seul l'audit garde la trace.
            $metadata['reason'] = 'locked';
        } elseif ($user) {
            // La ligne est verrouillee (FOR UPDATE) par la transaction de login : lecture puis ecriture sures.
            // Plafond SMALLINT pour ne jamais deborder la colonne.
            $attempts = min((int) $user->failed_login_attempts + 1, 32767);
            $update = ['failed_login_attempts' => $attempts];

            if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
                $update += ['status' => 'locked', 'locked_until' => now()->addMinutes(self::LOCK_MINUTES)];
            }
            DB::table('users')->where('id', $user->id)->update($update);

            if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
                $this->audit->record('auth.account_locked', $user->id, 'user', $user->id, ['failed_attempts' => $attempts], $request);
            }
        }

        $this->audit->record('auth.login_failed', $user?->id, 'user', $user?->id, $metadata, $request);
    }
}
