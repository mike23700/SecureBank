<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Correctifs du cycle 2 (N2, N3, N4, complement S3). Migration separee de la 000013 : les bases deja migrees la recoivent.
 *
 * - N2 : colonne tx_id (imposee par trigger) sur transfers et ledger_entries ; une ecriture doit appartenir a un
 *   transfert `completed` insere dans la meme transaction, avec les jambes exactes (2 ecritures, ou 4 pour une conversion).
 * - S3 : une conversion de devise (type `exchange` ou transfert inter-devises) passe par les portefeuilles systeme
 *   `exchange` des deux devises (jambes du ledger sous le meme transfer_id) ; aucun portefeuille systeme n'est
 *   destination d'un transfert, la source systeme n'existe que pour un depot depuis `bank`.
 * - N3 : un portefeuille est cree avec balance = 0 et version = 0.
 * - N4 : nom et statut d'un portefeuille systeme sont immuables.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('ALTER TABLE transfers ADD COLUMN tx_id bigint NOT NULL DEFAULT txid_current()');
        DB::unprepared('ALTER TABLE ledger_entries ADD COLUMN tx_id bigint NOT NULL DEFAULT txid_current()');

        DB::unprepared(<<<'SQL'

CREATE OR REPLACE FUNCTION securebank_stamp_txid() RETURNS trigger
LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
BEGIN
    -- Imposee par la base : l'appelant ne peut pas choisir la transaction d'origine d'une ligne.
    NEW.tx_id := txid_current();
    RETURN NEW;
END;
$$;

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

CREATE OR REPLACE FUNCTION securebank_check_ledger_entry() RETURNS trigger
LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
DECLARE
    t transfers%ROWTYPE;
    r record;
    prev bigint;
    expected bigint;
    wallet_balance bigint;
    xw_src uuid;
    xw_dst uuid;
    n_total int;
    n_expected int;
    n_matched int;
BEGIN
    -- 0. L'ecriture appartient a un transfert `completed` insere dans la MEME transaction.
    SELECT * INTO t FROM transfers WHERE id = NEW.transfer_id;
    IF NEW.tx_id <> t.tx_id THEN
        RAISE EXCEPTION 'Ledger entry % was not inserted in the same transaction as transfer %', NEW.id, NEW.transfer_id
            USING ERRCODE = 'check_violation';
    END IF;
    IF t.status <> 'completed' THEN
        RAISE EXCEPTION 'Only a completed transfer may have ledger entries (transfer %)', NEW.transfer_id
            USING ERRCODE = 'check_violation';
    END IF;

    -- 1. Equilibre par devise sur l'ensemble des ecritures du transfert.
    FOR r IN
        SELECT currency, SUM(CASE direction WHEN 'debit' THEN amount ELSE -amount END) AS diff
        FROM ledger_entries WHERE transfer_id = NEW.transfer_id
        GROUP BY currency
        HAVING SUM(CASE direction WHEN 'debit' THEN amount ELSE -amount END) <> 0
    LOOP
        RAISE EXCEPTION 'Ledger unbalanced for transfer % in %: debits - credits = %', NEW.transfer_id, r.currency, r.diff
            USING ERRCODE = 'check_violation';
    END LOOP;

    -- 2. Jambes attendues, verifiees une fois (sur la derniere ecriture du transfert) : nombre borne, montants et portefeuilles exacts.
    IF NOT EXISTS (SELECT 1 FROM ledger_entries WHERE transfer_id = NEW.transfer_id AND id > NEW.id) THEN
        SELECT count(*) INTO n_total FROM ledger_entries WHERE transfer_id = t.id;
        IF t.source_currency = t.destination_currency THEN
            -- debit portefeuille source, credit portefeuille destination.
            n_expected := 2;
            SELECT count(*) INTO n_matched FROM (VALUES
                ('debit', t.source_wallet_id, t.source_amount),
                ('credit', t.destination_wallet_id, t.destination_amount)
            ) AS x(direction, wallet_id, amount)
            WHERE (SELECT count(*) FROM ledger_entries e WHERE e.transfer_id = t.id
                   AND e.direction = x.direction AND e.wallet_id = x.wallet_id AND e.amount = x.amount) = 1;
        ELSE
            -- Conversion, sous un meme transfer_id : debit source -> credit change (devise A) ; debit change (devise B) -> credit destination.
            n_expected := 4;
            SELECT id INTO xw_src FROM wallets WHERE is_system AND name = 'exchange' AND currency = t.source_currency;
            SELECT id INTO xw_dst FROM wallets WHERE is_system AND name = 'exchange' AND currency = t.destination_currency;
            SELECT count(*) INTO n_matched FROM (VALUES
                ('debit', t.source_wallet_id, t.source_amount),
                ('credit', xw_src, t.source_amount),
                ('debit', xw_dst, t.destination_amount),
                ('credit', t.destination_wallet_id, t.destination_amount)
            ) AS x(direction, wallet_id, amount)
            WHERE (SELECT count(*) FROM ledger_entries e WHERE e.transfer_id = t.id
                   AND e.direction = x.direction AND e.wallet_id = x.wallet_id AND e.amount = x.amount) = 1;
        END IF;
        IF n_total <> n_expected OR n_matched <> n_expected THEN
            RAISE EXCEPTION 'Ledger legs of transfer % do not match the transfer (expected % entries, found %, % matching)',
                t.id, n_expected, n_total, n_matched USING ERRCODE = 'check_violation';
        END IF;
    END IF;

    -- 3. Chainage : balance_after = balance_after precedent du portefeuille (0 au depart) -/+ montant.
    SELECT balance_after INTO prev FROM ledger_entries
    WHERE wallet_id = NEW.wallet_id AND id < NEW.id ORDER BY id DESC LIMIT 1;
    expected := COALESCE(prev, 0) + CASE NEW.direction WHEN 'credit' THEN NEW.amount ELSE -NEW.amount END;
    IF NEW.balance_after <> expected THEN
        RAISE EXCEPTION 'balance_after % of ledger entry % does not follow the wallet history (expected %)', NEW.balance_after, NEW.id, expected
            USING ERRCODE = 'check_violation';
    END IF;

    -- 4. La derniere ecriture du portefeuille doit egaler son solde final.
    IF NOT EXISTS (SELECT 1 FROM ledger_entries WHERE wallet_id = NEW.wallet_id AND id > NEW.id) THEN
        SELECT balance INTO wallet_balance FROM wallets WHERE id = NEW.wallet_id;
        IF wallet_balance <> NEW.balance_after THEN
            RAISE EXCEPTION 'balance_after % of ledger entry % differs from wallet balance %', NEW.balance_after, NEW.id, wallet_balance
                USING ERRCODE = 'check_violation';
        END IF;
    END IF;

    RETURN NULL;
END;
$$;

CREATE OR REPLACE FUNCTION securebank_check_wallet_insert() RETURNS trigger
LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
BEGIN
    IF NEW.balance <> 0 OR NEW.version <> 0 THEN
        RAISE EXCEPTION 'A wallet is created with balance 0 and version 0 (funds come from ledger entries only)'
            USING ERRCODE = 'check_violation';
    END IF;

    RETURN NEW;
END;
$$;
SQL);

        DB::unprepared('CREATE TRIGGER transfers_stamp_txid BEFORE INSERT ON transfers '
            .'FOR EACH ROW EXECUTE FUNCTION securebank_stamp_txid()');
        DB::unprepared('CREATE TRIGGER ledger_entries_stamp_txid BEFORE INSERT ON ledger_entries '
            .'FOR EACH ROW EXECUTE FUNCTION securebank_stamp_txid()');
        DB::unprepared('CREATE TRIGGER wallets_initial_state BEFORE INSERT ON wallets '
            .'FOR EACH ROW EXECUTE FUNCTION securebank_check_wallet_insert()');
        DB::unprepared('CREATE TRIGGER wallets_system_identity_immutable BEFORE UPDATE OF name, status ON wallets '
            .'FOR EACH ROW WHEN (OLD.is_system AND (OLD.name IS DISTINCT FROM NEW.name OR OLD.status IS DISTINCT FROM NEW.status)) '
            .'EXECUTE FUNCTION securebank_forbid_identity_change()');
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS wallets_system_identity_immutable ON wallets');
        DB::unprepared('DROP TRIGGER IF EXISTS wallets_initial_state ON wallets');
        DB::unprepared('DROP TRIGGER IF EXISTS ledger_entries_stamp_txid ON ledger_entries');
        DB::unprepared('DROP TRIGGER IF EXISTS transfers_stamp_txid ON transfers');

        // Restaure les fonctions du cycle 1 (migration 000013).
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

    IF src.is_system AND dst.is_system THEN
        RAISE EXCEPTION 'Transfer between two system wallets is forbidden' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.type = 'transfer' AND (src.is_system OR dst.is_system) THEN
        RAISE EXCEPTION 'A transfer requires two non-system wallets' USING ERRCODE = 'check_violation';
    END IF;
    IF src.is_system AND NEW.type NOT IN ('deposit', 'exchange') THEN
        RAISE EXCEPTION 'A system source wallet is only allowed for deposit or exchange' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.type = 'deposit' AND (NOT src.is_system OR src.name <> 'bank' OR dst.is_system) THEN
        RAISE EXCEPTION 'A deposit must come from the system bank wallet to a user wallet' USING ERRCODE = 'check_violation';
    END IF;
    IF src.is_system AND NEW.type = 'exchange' AND src.name <> 'exchange' THEN
        RAISE EXCEPTION 'An exchange may only use the system exchange wallet' USING ERRCODE = 'check_violation';
    END IF;
    IF dst.is_system AND (NEW.type <> 'exchange' OR dst.name <> 'exchange') THEN
        RAISE EXCEPTION 'A system destination wallet is only allowed for an exchange (exchange wallet)' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.status = 'completed' AND (src.status <> 'active' OR dst.status <> 'active') THEN
        RAISE EXCEPTION 'Both wallets must be active for a completed transfer' USING ERRCODE = 'check_violation';
    END IF;

    RETURN NEW;
END;
$$;

CREATE OR REPLACE FUNCTION securebank_check_ledger_entry() RETURNS trigger
LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
DECLARE
    r record;
    prev bigint;
    expected bigint;
    wallet_balance bigint;
BEGIN
    -- 1. Equilibre par devise sur l'ensemble des ecritures du transfert.
    FOR r IN
        SELECT currency, SUM(CASE direction WHEN 'debit' THEN amount ELSE -amount END) AS diff
        FROM ledger_entries WHERE transfer_id = NEW.transfer_id
        GROUP BY currency
        HAVING SUM(CASE direction WHEN 'debit' THEN amount ELSE -amount END) <> 0
    LOOP
        RAISE EXCEPTION 'Ledger unbalanced for transfer % in %: debits - credits = %', NEW.transfer_id, r.currency, r.diff
            USING ERRCODE = 'check_violation';
    END LOOP;

    -- 2. Chainage : balance_after = balance_after precedent du portefeuille (0 au depart) -/+ montant.
    SELECT balance_after INTO prev FROM ledger_entries
    WHERE wallet_id = NEW.wallet_id AND id < NEW.id ORDER BY id DESC LIMIT 1;
    expected := COALESCE(prev, 0) + CASE NEW.direction WHEN 'credit' THEN NEW.amount ELSE -NEW.amount END;
    IF NEW.balance_after <> expected THEN
        RAISE EXCEPTION 'balance_after % of ledger entry % does not follow the wallet history (expected %)', NEW.balance_after, NEW.id, expected
            USING ERRCODE = 'check_violation';
    END IF;

    -- 3. La derniere ecriture du portefeuille doit egaler son solde final.
    IF NOT EXISTS (SELECT 1 FROM ledger_entries WHERE wallet_id = NEW.wallet_id AND id > NEW.id) THEN
        SELECT balance INTO wallet_balance FROM wallets WHERE id = NEW.wallet_id;
        IF wallet_balance <> NEW.balance_after THEN
            RAISE EXCEPTION 'balance_after % of ledger entry % differs from wallet balance %', NEW.balance_after, NEW.id, wallet_balance
                USING ERRCODE = 'check_violation';
        END IF;
    END IF;

    RETURN NULL;
END;
$$;
SQL);

        DB::unprepared('DROP FUNCTION IF EXISTS securebank_check_wallet_insert()');
        DB::unprepared('DROP FUNCTION IF EXISTS securebank_stamp_txid()');
        DB::unprepared('ALTER TABLE ledger_entries DROP COLUMN IF EXISTS tx_id');
        DB::unprepared('ALTER TABLE transfers DROP COLUMN IF EXISTS tx_id');
    }
};
