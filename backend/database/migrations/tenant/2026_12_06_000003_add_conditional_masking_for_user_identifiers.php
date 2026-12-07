<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $conn = DB::connection('tenant');

        $conn->statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION _audit_redact_jsonb(
                p_table text,
                p_data jsonb,
                p_secrets text[],
                p_pii text[],
                p_setting_key text DEFAULT '',
                p_row_kind text DEFAULT ''
            )
            RETURNS jsonb
            LANGUAGE plpgsql
            IMMUTABLE
            AS $$
            DECLARE
                v_result jsonb := '{}'::jsonb;
                v_key text;
                v_val jsonb;
                v_lower text;
                v_text text;
                v_setting_key text;
                v_row_kind text;
                v_out_bytes integer;
            BEGIN
                IF p_data IS NULL THEN
                    RETURN NULL;
                END IF;

                v_setting_key := CASE
                    WHEN p_table = 'tenant_settings' THEN COALESCE(NULLIF(p_setting_key, ''), p_data ->> 'key', '')
                    ELSE ''
                END;
                v_row_kind := CASE
                    WHEN p_table = 'user_identifiers' THEN lower(COALESCE(NULLIF(p_row_kind, ''), p_data ->> 'kind', ''))
                    ELSE ''
                END;

                FOR v_key, v_val IN SELECT key, value FROM jsonb_each(p_data)
                LOOP
                    v_lower := lower(v_key);

                    IF jsonb_typeof(v_val) = 'null' THEN
                        v_result := v_result || jsonb_build_object(v_key, 'null'::jsonb);

                    ELSIF v_key = ANY(p_secrets)
                        OR v_lower ~ '(password|remember_token|secret|token|api_key|private_key|credential)'
                        OR (p_table = 'tenant_settings' AND v_key = 'value' AND lower(v_setting_key) ~ '(password|secret|token|api_key|private_key|credential|webhook)')
                    THEN
                        v_result := v_result || jsonb_build_object(v_key, to_jsonb('[REDACTED]'::text));

                    ELSIF p_table = 'user_identifiers' AND v_key IN ('value', 'value_normalised') THEN
                        IF v_row_kind IN ('mobile', 'email') THEN
                            v_text := btrim(v_val::text, '"');
                            IF length(v_text) > 4 THEN
                                v_result := v_result || jsonb_build_object(v_key, to_jsonb('***' || right(v_text, 4)));
                            ELSE
                                v_result := v_result || jsonb_build_object(v_key, to_jsonb('***'::text));
                            END IF;
                        ELSIF octet_length(v_val::text) > 2048 THEN
                            v_result := v_result || jsonb_build_object(
                                v_key,
                                to_jsonb('[TRUNCATED:' || octet_length(v_val::text)::text || 'B]')
                            );
                        ELSE
                            v_result := v_result || jsonb_build_object(v_key, v_val);
                        END IF;

                    ELSIF v_key = ANY(p_pii) THEN
                        IF v_lower ~ '(mobile|phone|email)' THEN
                            v_text := btrim(v_val::text, '"');
                            IF length(v_text) > 4 THEN
                                v_result := v_result || jsonb_build_object(v_key, to_jsonb('***' || right(v_text, 4)));
                            ELSE
                                v_result := v_result || jsonb_build_object(v_key, to_jsonb('***'::text));
                            END IF;
                        ELSE
                            v_result := v_result || jsonb_build_object(v_key, to_jsonb('[CHANGED]'::text));
                        END IF;

                    ELSIF octet_length(v_val::text) > 2048 THEN
                        v_result := v_result || jsonb_build_object(
                            v_key,
                            to_jsonb('[TRUNCATED:' || octet_length(v_val::text)::text || 'B]')
                        );

                    ELSE
                        v_result := v_result || jsonb_build_object(v_key, v_val);
                    END IF;
                END LOOP;

                v_out_bytes := octet_length(v_result::text);
                IF v_out_bytes > 16384 THEN
                    RETURN jsonb_build_object('_truncated', true, '_bytes', v_out_bytes);
                END IF;

                RETURN v_result;
            END;
            $$
        SQL);

        $conn->statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_row_change()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                v_pk_cols text[];
                v_secret_cols text[];
                v_pii_cols text[];
                v_raw_old jsonb := NULL;
                v_raw_new jsonb := NULL;
                v_ref jsonb;
                v_pk_parts text[] := ARRAY[]::text[];
                v_pk_col text;
                v_row_pk text;
                v_changed_fields text[] := ARRAY[]::text[];
                v_filtered_old jsonb := NULL;
                v_filtered_new jsonb := NULL;
                v_key text;
                v_actor char(26);
                v_impersonator char(26);
                v_request_id text;
                v_source text;
            BEGIN
                v_pk_cols := string_to_array(COALESCE(NULLIF(TG_ARGV[0], ''), 'id'), ',');
                v_secret_cols := CASE
                    WHEN COALESCE(TG_ARGV[1], '') = '' THEN ARRAY[]::text[]
                    ELSE string_to_array(TG_ARGV[1], ',')
                END;
                v_pii_cols := CASE
                    WHEN COALESCE(TG_ARGV[2], '') = '' THEN ARRAY[]::text[]
                    ELSE string_to_array(TG_ARGV[2], ',')
                END;

                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    BEGIN
                        v_raw_old := to_jsonb(OLD);
                    EXCEPTION WHEN untranslatable_character THEN
                        v_raw_old := regexp_replace(to_json(OLD)::text, '(?<!\\)\\u0000', '', 'g')::jsonb;
                    END;
                END IF;
                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    BEGIN
                        v_raw_new := to_jsonb(NEW);
                    EXCEPTION WHEN untranslatable_character THEN
                        v_raw_new := regexp_replace(to_json(NEW)::text, '(?<!\\)\\u0000', '', 'g')::jsonb;
                    END;
                END IF;

                v_ref := COALESCE(v_raw_new, v_raw_old);

                IF array_length(v_pk_cols, 1) = 1 THEN
                    v_row_pk := COALESCE(v_ref ->> v_pk_cols[1], '');
                ELSE
                    FOREACH v_pk_col IN ARRAY v_pk_cols
                    LOOP
                        v_pk_parts := array_append(v_pk_parts, v_pk_col || '=' || COALESCE(v_ref ->> v_pk_col, ''));
                    END LOOP;
                    v_row_pk := array_to_string(v_pk_parts, '|');
                END IF;

                IF TG_OP = 'UPDATE' THEN
                    v_filtered_old := '{}'::jsonb;
                    v_filtered_new := '{}'::jsonb;

                    FOR v_key IN SELECT key FROM jsonb_object_keys(v_raw_new) AS key
                    LOOP
                        IF (v_raw_old -> v_key) IS DISTINCT FROM (v_raw_new -> v_key) THEN
                            v_changed_fields := array_append(v_changed_fields, v_key);
                            v_filtered_old := v_filtered_old || jsonb_build_object(v_key, COALESCE(v_raw_old -> v_key, 'null'::jsonb));
                            v_filtered_new := v_filtered_new || jsonb_build_object(v_key, COALESCE(v_raw_new -> v_key, 'null'::jsonb));
                        END IF;
                    END LOOP;

                    IF COALESCE(array_length(v_changed_fields, 1), 0) = 0 THEN
                        RETURN NEW;
                    END IF;
                ELSIF TG_OP = 'INSERT' THEN
                    v_filtered_new := v_raw_new;
                ELSIF TG_OP = 'DELETE' THEN
                    v_filtered_old := v_raw_old;
                END IF;

                v_actor := NULLIF(current_setting('app.actor_user_id', true), '');
                v_impersonator := NULLIF(current_setting('app.impersonator_user_id', true), '');
                v_request_id := NULLIF(current_setting('app.request_id', true), '');
                v_source := COALESCE(NULLIF(current_setting('app.source', true), ''), 'unattributed');

                INSERT INTO db_audit_events (
                    table_name,
                    operation,
                    row_pk,
                    actor_user_id,
                    impersonator_user_id,
                    request_id,
                    source,
                    old_values,
                    new_values,
                    changed_fields
                ) VALUES (
                    TG_TABLE_NAME,
                    TG_OP,
                    v_row_pk,
                    v_actor,
                    v_impersonator,
                    v_request_id,
                    v_source,
                    _audit_redact_jsonb(
                        TG_TABLE_NAME,
                        v_filtered_old,
                        v_secret_cols,
                        v_pii_cols,
                        CASE WHEN TG_TABLE_NAME = 'tenant_settings' THEN COALESCE(v_ref ->> 'key', '') ELSE '' END,
                        CASE WHEN TG_TABLE_NAME = 'user_identifiers' THEN COALESCE(v_ref ->> 'kind', '') ELSE '' END
                    ),
                    _audit_redact_jsonb(
                        TG_TABLE_NAME,
                        v_filtered_new,
                        v_secret_cols,
                        v_pii_cols,
                        CASE WHEN TG_TABLE_NAME = 'tenant_settings' THEN COALESCE(v_ref ->> 'key', '') ELSE '' END,
                        CASE WHEN TG_TABLE_NAME = 'user_identifiers' THEN COALESCE(v_ref ->> 'kind', '') ELSE '' END
                    ),
                    CASE WHEN TG_OP = 'UPDATE' THEN v_changed_fields ELSE NULL END
                );

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$
        SQL);
    }

    public function down(): void
    {
        $conn = DB::connection('tenant');
        $conn->statement('DROP FUNCTION IF EXISTS _audit_redact_jsonb(text, jsonb, text[], text[], text, text)');
    }
};
