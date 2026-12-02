<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\ClientesDaApi;
use Illuminate\Console\Command;

/**
 * Gera a chave de um cliente da API v1 ({@see ClientesDaApi}) e mostra a entrada para `API_KEYS`. Não grava
 * nada: a chave vai para o ambiente do servidor (Forge > Environment) e para o cliente por canal seguro.
 */
final class GerarChaveApiCommand extends Command
{
    protected $signature = 'disparo:gerar-chave-api {cliente : nome do cliente (a-z, 0-9, _ e -)}';

    protected $description = 'Gera uma chave da API v1 para um cliente e mostra a entrada de API_KEYS';

    public function handle(): int
    {
        $cliente = (string) $this->argument('cliente');

        if (! ClientesDaApi::nomeValido($cliente)) {
            $this->error('Nome inválido: use só a-z, 0-9, _ e -, até 30 caracteres.');

            return self::FAILURE;
        }

        if (isset(ClientesDaApi::chaves()[$cliente])) {
            $this->warn('Já existe chave para "'.$cliente.'": troque a entrada em API_KEYS para rotacionar.');
        }

        $chave = bin2hex(random_bytes(24));

        $this->line('Acrescente em API_KEYS (separando por vírgula das outras) e mande a chave ao cliente por canal seguro:');
        $this->line($cliente.':'.$chave);

        return self::SUCCESS;
    }
}
