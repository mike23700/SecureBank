<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Invariants financiers garantis par la base (et non par le seul code applicatif).
 *
 * - transfers (BEFORE INSERT) : coherence type / portefeuilles systeme / statut.
 * - ledger_entries (deferre, fin de transaction) : debits = credits par transfert et par devise,
 *   chainage des balance_after, dernier balance_after = solde du portefeuille.
 * - transfers (deferre) : un transfert `completed` a au moins une ecriture.
 * - wallets (deferre) : tout changement de solde est adosse a une ecriture du ledger.
 * - wallets / currencies : identite (devise, proprietaire, is_system, code, unite) immuable.
 *
 * Hypothese : un portefeuille demarre a 0 ; tout solde doit provenir d'ecritures du ledger
 * (un depot passe par le portefeuille systeme `bank`).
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

CREATE OR REPLACE FUNCTION securebank_check_transfer_has_entries() RETURNS trigger
LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
BEGIN
    IF NEW.status = 'completed' AND NOT EXISTS (SELECT 1 FROM ledger_entries WHERE transfer_id = NEW.id) THEN
        RAISE EXCEPTION 'Completed transfer % has no ledger entries', NEW.id USING ERRCODE = 'check_violation';
    END IF;

    RETURN NULL;
END;
$$;

CREATE OR REPLACE FUNCTION securebank_check_wallet_balance_backed() RETURNS trigger
LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
DECLARE
    last_balance bigint;
    wallet_balance bigint;
BEGIN
    SELECT balance INTO wallet_balance FROM wallets WHERE id = NEW.id;
    SELECT balance_after INTO last_balance FROM ledger_entries WHERE wallet_id = NEW.id ORDER BY id DESC LIMIT 1;
    IF wallet_balance <> COALESCE(last_balance, 0) THEN
        RAISE EXCEPTION 'Wallet % balance % is not backed by the ledger (last balance_after %)', NEW.id, wallet_balance, COALESCE(last_balance, 0)
            USING ERRCODE = 'check_violation';
    END IF;

    RETURN NULL;
END;
$$;

CREATE OR REPLACE FUNCTION securebank_forbid_identity_change() RETURNS trigger
LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
BEGIN
    RAISE EXCEPTION 'Identity columns of % are immutable', TG_TABLE_NAME USING ERRCODE = 'integrity_constraint_violation';
END;
$$;
SQL);

        DB::unprepared('CREATE TRIGGER transfers_rules BEFORE INSERT ON transfers '
            .'FOR EACH ROW EXECUTE FUNCTION securebank_check_transfer_rules()');
        DB::unprepared('CREATE CONSTRAINT TRIGGER ledger_entries_integrity AFTER INSERT ON ledger_entries '
            .'DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION securebank_check_ledger_entry()');
        DB::unprepared('CREATE CONSTRAINT TRIGGER transfers_have_entries AFTER INSERT ON transfers '
            .'DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION securebank_check_transfer_has_entries()');
        DB::unprepared('CREATE CONSTRAINT TRIGGER wallets_balance_backed AFTER UPDATE OF balance ON wallets '
            .'DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (OLD.balance IS DISTINCT FROM NEW.balance) '
            .'EXECUTE FUNCTION securebank_check_wallet_balance_backed()');
        // AFTER (et non BEFORE) : sur un portefeuille reference, la cle etrangere (declenchee avant, ordre alphabetique) reste la premiere erreur.
        DB::unprepared('CREATE TRIGGER wallets_identity_immutable AFTER UPDATE OF currency, is_system, user_id ON wallets '
            .'FOR EACH ROW WHEN (OLD.currency IS DISTINCT FROM NEW.currency OR OLD.is_system IS DISTINCT FROM NEW.is_system '
            .'OR OLD.user_id IS DISTINCT FROM NEW.user_id) EXECUTE FUNCTION securebank_forbid_identity_change()');
        DB::unprepared('CREATE TRIGGER currencies_identity_immutable BEFORE UPDATE OF code, minor_unit ON currencies '
            .'FOR EACH ROW WHEN (OLD.code IS DISTINCT FROM NEW.code OR OLD.minor_unit IS DISTINCT FROM NEW.minor_unit) '
            .'EXECUTE FUNCTION securebank_forbid_identity_change()');
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS currencies_identity_immutable ON currencies');
        DB::unprepared('DROP TRIGGER IF EXISTS wallets_identity_immutable ON wallets');
        DB::unprepared('DROP TRIGGER IF EXISTS wallets_balance_backed ON wallets');
        DB::unprepared('DROP TRIGGER IF EXISTS transfers_have_entries ON transfers');
        DB::unprepared('DROP TRIGGER IF EXISTS ledger_entries_integrity ON ledger_entries');
        DB::unprepared('DROP TRIGGER IF EXISTS transfers_rules ON transfers');
        foreach ([
            'securebank_forbid_identity_change()', 'securebank_check_wallet_balance_backed()',
            'securebank_check_transfer_has_entries()', 'securebank_check_ledger_entry()',
            'securebank_check_transfer_rules()',
        ] as $function) {
            DB::unprepared("DROP FUNCTION IF EXISTS {$function}");
        }
    }
};
