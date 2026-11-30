<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The deferred balance check runs at commit, whatever tenant the session is
 * on by then. Under row-level security it used to see only the lines of that
 * tenant, so a transaction that posted for a tenant and committed after
 * leaving it (the outbox relay does exactly that) saw no lines and failed
 * every balanced entry. The check now looks at the entry as its own tenant,
 * and puts the session's tenant back before it returns.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION journal_entry_assert_balanced(entry uuid, tenant uuid) RETURNS void LANGUAGE plpgsql AS $$
            DECLARE
                debits bigint;
                credits bigint;
                line_count integer;
                session_tenant text := current_setting('app.tenant_id', true);
            BEGIN
                PERFORM set_config('app.tenant_id', tenant::text, true);

                SELECT coalesce(sum(debit), 0), coalesce(sum(credit), 0), count(*)
                  INTO debits, credits, line_count
                  FROM journal_lines WHERE entry_id = entry;

                PERFORM set_config('app.tenant_id', coalesce(session_tenant, ''), true);

                IF line_count < 2 OR debits <> credits THEN
                    RAISE EXCEPTION 'journal entry % does not balance: % debit vs % credit over % line(s)', entry, debits, credits, line_count
                        USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;

            CREATE OR REPLACE FUNCTION journal_entries_must_balance() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM journal_entry_assert_balanced(NEW.id, NEW.tenant_id);
                RETURN NULL;
            END;
            $$;

            CREATE OR REPLACE FUNCTION journal_lines_must_balance() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM journal_entry_assert_balanced(NEW.entry_id, NEW.tenant_id);
                RETURN NULL;
            END;
            $$;

            DROP FUNCTION IF EXISTS journal_entry_assert_balanced(uuid);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION journal_entry_assert_balanced(entry uuid) RETURNS void LANGUAGE plpgsql AS $$
            DECLARE
                debits bigint;
                credits bigint;
                line_count integer;
            BEGIN
                SELECT coalesce(sum(debit), 0), coalesce(sum(credit), 0), count(*)
                  INTO debits, credits, line_count
                  FROM journal_lines WHERE entry_id = entry;

                IF line_count < 2 OR debits <> credits THEN
                    RAISE EXCEPTION 'journal entry % does not balance: % debit vs % credit over % line(s)', entry, debits, credits, line_count
                        USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;

            CREATE OR REPLACE FUNCTION journal_entries_must_balance() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM journal_entry_assert_balanced(NEW.id);
                RETURN NULL;
            END;
            $$;

            CREATE OR REPLACE FUNCTION journal_lines_must_balance() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM journal_entry_assert_balanced(NEW.entry_id);
                RETURN NULL;
            END;
            $$;

            DROP FUNCTION IF EXISTS journal_entry_assert_balanced(uuid, uuid);
            SQL);
    }
};
