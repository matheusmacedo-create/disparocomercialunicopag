<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campanha criada pela API (integração do painel de marketing, 01/12/2026):
 *  - `api_cliente`: quem criou o rascunho (nome da chave em API_KEYS; `padrao` = a API_KEY antiga);
 *  - `idempotencia_chave` + `idempotencia_hash`: o header `Idempotency-Key` e o hash do corpo. A mesma chave
 *    do mesmo cliente devolve a campanha já criada; com corpo diferente, 409. Único por cliente;
 *  - `publico_rejeitados`: contas do público por account_id que não viraram contato
 *    ([{account_id, motivo}]), para a prévia contar por motivo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->string('api_cliente', 30)->nullable()->after('criado_por');
            $table->string('idempotencia_chave', 100)->nullable()->after('api_cliente');
            $table->string('idempotencia_hash', 64)->nullable()->after('idempotencia_chave');
            $table->json('publico_rejeitados')->nullable()->after('publico');
            $table->unique(['api_cliente', 'idempotencia_chave'], 'campaigns_idempotencia_unique');
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->dropUnique('campaigns_idempotencia_unique');
            $table->dropColumn(['api_cliente', 'idempotencia_chave', 'idempotencia_hash', 'publico_rejeitados']);
        });
    }
};
