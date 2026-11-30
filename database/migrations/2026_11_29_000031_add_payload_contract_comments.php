<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Documenta o contrato de payload (DOS-034 / DTC-015 / ETP-049).
 *
 * O contrato também vive em `docs/TECHNICAL_DOCUMENTATION.md`; o comentário de
 * coluna garante que qualquer introspecção do banco veja a semântica, mesmo
 * fora do código PHP.
 *
 * - `audit_logs.before`/`after`: objeto JSON `{campo: valor}` com o estado
 *   relevante da entidade antes/depois da ação; `NULL` quando o evento não
 *   altera estado ou não há diff. Nunca contém senha, token ou PII dispensável.
 * - `mail_outbox.payload`: envelope JSON versionado (`payload_version >= 1`)
 *   `{"version":1,"mailable":"<classe>","payload":"<base64 serializado>"}`.
 *   Linhas legadas (`payload_version = 0`) guardam o mailable serializado
 *   diretamente e são restauradas apenas pela lista fechada de classes.
 */
class AddPayloadContractComments extends Migration
{
    public function up(): void
    {
        DB::statement(
            'ALTER TABLE `audit_logs` MODIFY `before` JSON NULL '
            ."COMMENT 'Contrato: JSON {campo: valor_anterior} da entidade antes da acao; NULL quando nao ha diff. Sem senha/token/PII dispensavel.'"
        );

        DB::statement(
            'ALTER TABLE `audit_logs` MODIFY `after` JSON NULL '
            ."COMMENT 'Contrato: JSON {campo: valor_novo} da entidade apos a acao; apenas campos relevantes; NULL quando nao ha diff. Sem senha/token/PII dispensavel.'"
        );

        DB::statement(
            'ALTER TABLE `mail_outbox` MODIFY `payload` LONGTEXT NULL '
            ."COMMENT 'Contrato versao em payload_version: >=1 envelope JSON {version,mailable,payload(base64)}; 0=legado serializado. Desserializar somente Classes permitidas.'"
        );
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE `audit_logs` MODIFY `before` JSON NULL COMMENT ''");
        DB::statement("ALTER TABLE `audit_logs` MODIFY `after` JSON NULL COMMENT ''");
        DB::statement("ALTER TABLE `mail_outbox` MODIFY `payload` LONGTEXT NULL COMMENT ''");
    }
}
