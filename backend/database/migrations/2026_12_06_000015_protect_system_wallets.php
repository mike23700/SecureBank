<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * N7 : un portefeuille systeme ne peut pas etre supprime (BEFORE DELETE), et une conversion `completed`
 * exige que les portefeuilles systeme `exchange` des deux devises soient actifs.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION securebank_check_transfer_rules() RETURNS trigger
LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
DECLARE
    w record;
    src wallets%ROWTYPE;
    dst wallets%ROWTYPE;
BEGIN
    -- Verrou partage en ordre d'id croissant : un portefeuille ne peut pas etre gele en cours de transfert.
    FOR w IN SELECT * FROM wallets WHERE id IN (NEW.source_wallet_id, NEW.destination_wallet_id) ORDER BY id FOR SHARE LOOP
        IF w.id = NEW.source_wallet_id THEN src := w; END IF;
        IF w.id = NEW.destination_wallet_id THEN dst := w; END IF;
    END LOOP;

    -- Portefeuille inexistant : la cle etrangere produira l'erreur.
    IF src.id IS NULL OR dst.id IS NULL THEN
        RETURN NEW;
    END IF;

    -- Devise incoherente avec le portefeuille : la cle etrangere composite produira l'erreur.
    IF src.currency <> NEW.source_currency OR dst.currency <> NEW.destination_currency THEN
        RETURN NEW;
    END IF;

    IF dst.is_system THEN
        RAISE EXCEPTION 'A system wallet cannot be the destination of a transfer row' USING ERRCODE = 'check_violation';
    END IF;
    IF src.is_system AND NEW.type <> 'deposit' THEN
        RAISE EXCEPTION 'A system source wallet is only allowed for a deposit' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.type = 'deposit' AND (NOT src.is_system OR src.name <> 'bank') THEN
        RAISE EXCEPTION 'A deposit must come from the system bank wallet' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.type = 'deposit' AND NEW.source_currency <> NEW.destination_currency THEN
        RAISE EXCEPTION 'A deposit is made in the currency of the destination wallet' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.type = 'exchange' AND NEW.source_currency = NEW.destination_currency THEN
        RAISE EXCEPTION 'An exchange requires two different currencies' USING ERRCODE = 'check_violation';
    END IF;
    -- Toute conversion passe par les portefeuilles systeme de change des deux devises.
    IF NEW.source_currency <> NEW.destination_currency
       AND (SELECT count(*) FROM wallets WHERE is_system AND name = 'exchange'
            AND currency IN (NEW.source_currency, NEW.destination_currency)) <> 2 THEN
        RAISE EXCEPTION 'A currency conversion requires the system exchange wallet of both currencies' USING ERRCODE = 'check_violation';
    END IF;
    -- N7 : une conversion completee exige que les portefeuilles systeme de change des deux devises soient actifs.
    IF NEW.status = 'completed' AND NEW.source_currency <> NEW.destination_currency
       AND EXISTS (SELECT 1 FROM wallets WHERE is_system AND name = 'exchange' AND status <> 'active'
                   AND currency IN (NEW.source_currency, NEW.destination_currency)) THEN
        RAISE EXCEPTION 'The system exchange wallets must be active for a currency conversion' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.status = 'completed' AND (src.status <> 'active' OR dst.status <> 'active') THEN
        RAISE EXCEPTION 'Both wallets must be active for a completed transfer' USING ERRCODE = 'check_violation';
    END IF;

    RETURN NEW;
END;
$$;

CREATE OR REPLACE FUNCTION securebank_forbid_system_wallet_delete() RETURNS trigger
LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
BEGIN
    RAISE EXCEPTION 'A system wallet cannot be deleted' USING ERRCODE = 'integrity_constraint_violation';
END;
$$;
SQL);

        DB::unprepared('CREATE TRIGGER wallets_system_no_delete BEFORE DELETE ON wallets '
            .'FOR EACH ROW WHEN (OLD.is_system) EXECUTE FUNCTION securebank_forbid_system_wallet_delete()');
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS wallets_system_no_delete ON wallets');
        DB::unprepared('DROP FUNCTION IF EXISTS securebank_forbid_system_wallet_delete()');
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION securebank_check_transfer_rules() RETURNS trigger
LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
DECLARE
    w record;
    src wallets%ROWTYPE;
    dst wallets%ROWTYPE;
BEGIN
    -- Verrou partage en ordre d'id croissant : un portefeuille ne peut pas etre gele en cours de transfert.
    FOR w IN SELECT * FROM wallets WHERE id IN (NEW.source_wallet_id, NEW.destination_wallet_id) ORDER BY id FOR SHARE LOOP
        IF w.id = NEW.source_wallet_id THEN src := w; END IF;
        IF w.id = NEW.destination_wallet_id THEN dst := w; END IF;
    END LOOP;

    -- Portefeuille inexistant : la cle etrangere produira l'erreur.
    IF src.id IS NULL OR dst.id IS NULL THEN
        RETURN NEW;
    END IF;

    -- Devise incoherente avec le portefeuille : la cle etrangere composite produira l'erreur.
    IF src.currency <> NEW.source_currency OR dst.currency <> NEW.destination_currency THEN
        RETURN NEW;
    END IF;

    IF dst.is_system THEN
        RAISE EXCEPTION 'A system wallet cannot be the destination of a transfer row' USING ERRCODE = 'check_violation';
    END IF;
    IF src.is_system AND NEW.type <> 'deposit' THEN
        RAISE EXCEPTION 'A system source wallet is only allowed for a deposit' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.type = 'deposit' AND (NOT src.is_system OR src.name <> 'bank') THEN
        RAISE EXCEPTION 'A deposit must come from the system bank wallet' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.type = 'deposit' AND NEW.source_currency <> NEW.destination_currency THEN
        RAISE EXCEPTION 'A deposit is made in the currency of the destination wallet' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.type = 'exchange' AND NEW.source_currency = NEW.destination_currency THEN
        RAISE EXCEPTION 'An exchange requires two different currencies' USING ERRCODE = 'check_violation';
    END IF;
    -- Toute conversion passe par les portefeuilles systeme de change des deux devises.
    IF NEW.source_currency <> NEW.destination_currency
       AND (SELECT count(*) FROM wallets WHERE is_system AND name = 'exchange'
            AND currency IN (NEW.source_currency, NEW.destination_currency)) <> 2 THEN
        RAISE EXCEPTION 'A currency conversion requires the system exchange wallet of both currencies' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.status = 'completed' AND (src.status <> 'active' OR dst.status <> 'active') THEN
        RAISE EXCEPTION 'Both wallets must be active for a completed transfer' USING ERRCODE = 'check_violation';
    END IF;

    RETURN NEW;
END;
$$;
SQL);
    }
};
