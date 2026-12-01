<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Quem chama a API v1. Cada integração tem a própria chave (`API_KEYS=marketing:chave,kyc:chave`): um
 * vazamento de um lado troca só aquela chave, e a trilha diz quem criou cada rascunho e cada bloqueio.
 * A `API_KEY` antiga continua valendo como o cliente `padrao` (MCP e KYC de hoje), até ser migrada.
 *
 * Nome do cliente: letras minúsculas, dígitos, `_` e `-`, até 30 caracteres (vira `origem` da supressão).
 * Chave nomeada: pelo menos {@see self::TAMANHO_MINIMO} caracteres; entrada fora disso é ignorada e o
 * `disparo:diagnostico` avisa.
 */
final class ClientesDaApi
{
    public const PADRAO = 'padrao';

    public const TAMANHO_MINIMO = 32;

    /**
     * Cliente dono da chave informada, ou null. Compara com todas, em tempo constante.
     */
    public static function identificar(string $informada): ?string
    {
        if ($informada === '') {
            return null;
        }

        $achado = null;

        foreach (self::chaves() as $cliente => $chave) {
            if (hash_equals($chave, $informada) && $achado === null) {
                $achado = $cliente;
            }
        }

        return $achado;
    }

    /** Alguma chave configurada (sem nenhuma, a API está desligada). */
    public static function configurada(): bool
    {
        return self::chaves() !== [];
    }

    /**
     * cliente => chave. A `API_KEY` antiga entra como `padrao`.
     *
     * @return array<string, string>
     */
    public static function chaves(): array
    {
        $chaves = [];

        foreach (self::entradas() as [$cliente, $chave]) {
            if (self::nomeValido($cliente) && mb_strlen($chave) >= self::TAMANHO_MINIMO && ! isset($chaves[$cliente])) {
                $chaves[$cliente] = $chave;
            }
        }

        $padrao = trim((string) config('disparo.api_key'));

        if ($padrao !== '' && ! isset($chaves[self::PADRAO])) {
            $chaves[self::PADRAO] = $padrao;
        }

        return $chaves;
    }

    /**
     * Entradas de `API_KEYS` que foram ignoradas (nome inválido, chave curta ou nome repetido), só pelo nome.
     *
     * @return list<string>
     */
    public static function ignoradas(): array
    {
        $vistos = [];
        $ignoradas = [];

        foreach (self::entradas() as [$cliente, $chave]) {
            if (! self::nomeValido($cliente) || mb_strlen($chave) < self::TAMANHO_MINIMO || isset($vistos[$cliente])) {
                $ignoradas[] = $cliente === '' ? '(sem nome)' : $cliente;

                continue;
            }

            $vistos[$cliente] = true;
        }

        return $ignoradas;
    }

    public static function nomeValido(string $cliente): bool
    {
        return preg_match('/^[a-z0-9_-]{1,30}$/', $cliente) === 1;
    }

    /** @return list<array{0: string, 1: string}> */
    private static function entradas(): array
    {
        $entradas = [];

        foreach (explode(',', (string) config('disparo.api_keys')) as $par) {
            $par = trim($par);

            if ($par === '') {
                continue;
            }

            [$cliente, $chave] = array_pad(explode(':', $par, 2), 2, '');
            $entradas[] = [trim($cliente), trim($chave)];
        }

        return $entradas;
    }
}
