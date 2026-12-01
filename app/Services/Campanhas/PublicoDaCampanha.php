<?php

declare(strict_types=1);

namespace App\Services\Campanhas;

use App\Models\CampaignRecipient;
use Illuminate\Validation\Rule;

/**
 * O formato do `publico` de uma campanha (KB 4.6) num lugar só: as chaves que o
 * {@see MontadorDePublico} lê, a limpeza que o painel e a API gravam, e a validação da API.
 *
 * Chave desconhecida é ignorada pelo montador SEM aviso. Sem lista nem segmento o validador da
 * prévia recusa a campanha, mas uma exclusão com nome errado (ex.: `excluir_base`) deixaria passar
 * quem devia sair do público - por isso a API recusa chave desconhecida em vez de gravar o que
 * não vai ser lido (pedido de 01/12/2026, integração do painel de marketing).
 */
final class PublicoDaCampanha
{
    /** As chaves que o MontadorDePublico lê. `account_ids` só chega pela API (sem campo no formulário). */
    public const CHAVES = ['listas', 'segment_id', 'campanha_anterior', 'account_ids', 'excluir_listas', 'excluir_tags'];

    /** Contas por campanha no público por account_id. */
    public const MAXIMO_DE_CONTAS = 1000;

    /** As chaves de `campanha_anterior`. */
    public const CHAVES_CAMPANHA_ANTERIOR = ['campaign_id', 'status'];

    /**
     * Só o que o montador lê, com ids inteiros e sem vazios (chave a mais mudaria o hash da prévia
     * sem mudar o envio).
     *
     * @param  array<string, mixed>  $publico
     * @return array<string, mixed>
     */
    public static function limpar(array $publico): array
    {
        $ids = fn (mixed $valores): array => array_values(array_unique(array_filter(array_map('intval', (array) ($valores ?? [])))));
        $limpo = [];

        foreach (['listas', 'excluir_listas', 'excluir_tags'] as $chave) {
            if (($lista = $ids($publico[$chave] ?? null)) !== []) {
                $limpo[$chave] = $lista;
            }
        }

        if ((int) ($publico['segment_id'] ?? 0) > 0) {
            $limpo['segment_id'] = (int) $publico['segment_id'];
        }

        $anterior = (array) ($publico['campanha_anterior'] ?? []);

        if ((int) ($anterior['campaign_id'] ?? 0) > 0) {
            $limpo['campanha_anterior'] = [
                'campaign_id' => (int) $anterior['campaign_id'],
                'status' => array_values(array_filter(array_map('strval', (array) ($anterior['status'] ?? [])))),
            ];
        }

        if (($contas = self::contas($publico)) !== []) {
            $limpo['account_ids'] = $contas;
        }

        return $limpo;
    }

    /**
     * As contas do público por account_id, como texto (é string no contato), sem repetição.
     *
     * @param  array<string, mixed>  $publico
     * @return list<string>
     */
    public static function contas(array $publico): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn (mixed $id): string => is_scalar($id) ? trim((string) $id) : '', (array) ($publico['account_ids'] ?? [])),
            fn (string $id): bool => $id !== '' && $id !== '0',
        )));
    }

    /**
     * Pelo menos uma base, um segmento, uma campanha anterior ou uma lista de contas. Sem isso o montador
     * pegaria a base inteira de contatos.
     *
     * @param  array<string, mixed>  $publico
     */
    public static function temInclusao(array $publico): bool
    {
        $limpo = self::limpar($publico);

        return isset($limpo['listas']) || isset($limpo['segment_id']) || isset($limpo['campanha_anterior']) || isset($limpo['account_ids']);
    }

    /**
     * Chaves que o montador não lê (em `publico` e em `publico.campanha_anterior`).
     *
     * @param  array<array-key, mixed>  $publico
     * @return list<string>
     */
    public static function chavesDesconhecidas(array $publico): array
    {
        $desconhecidas = array_values(array_diff(array_map('strval', array_keys($publico)), self::CHAVES));

        if (is_array($publico['campanha_anterior'] ?? null)) {
            foreach (array_diff(array_map('strval', array_keys($publico['campanha_anterior'])), self::CHAVES_CAMPANHA_ANTERIOR) as $chave) {
                $desconhecidas[] = 'campanha_anterior.'.$chave;
            }
        }

        return $desconhecidas;
    }

    /**
     * Regras do Validator para `publico` na API. A chave desconhecida e a falta de inclusão são
     * conferidas à parte ({@see self::chavesDesconhecidas()}, {@see self::temInclusao()}), com
     * mensagem que diz o que está errado.
     *
     * @return array<string, mixed>
     */
    public static function regras(): array
    {
        return [
            'publico' => ['nullable', 'array'],
            'publico.listas' => ['sometimes', 'nullable', 'array'],
            'publico.listas.*' => ['integer', Rule::exists('contact_lists', 'id')],
            'publico.segment_id' => ['sometimes', 'nullable', 'integer', Rule::exists('segments', 'id')],
            'publico.campanha_anterior' => ['sometimes', 'nullable', 'array'],
            'publico.campanha_anterior.campaign_id' => ['required_with:publico.campanha_anterior', 'integer', Rule::exists('campaigns', 'id')],
            'publico.campanha_anterior.status' => ['sometimes', 'nullable', 'array'],
            'publico.campanha_anterior.status.*' => ['string', Rule::in(array_keys(CampaignRecipient::statusLabels()))],
            'publico.account_ids' => ['sometimes', 'nullable', 'array', 'max:'.self::MAXIMO_DE_CONTAS],
            'publico.account_ids.*' => ['integer', 'min:1'],
            'publico.excluir_listas' => ['sometimes', 'nullable', 'array'],
            'publico.excluir_listas.*' => ['integer', Rule::exists('contact_lists', 'id')],
            'publico.excluir_tags' => ['sometimes', 'nullable', 'array'],
            'publico.excluir_tags.*' => ['integer', Rule::exists('tags', 'id')],
        ];
    }

    /** @return array<string, string> */
    public static function mensagens(): array
    {
        return [
            'publico.listas.*.exists' => 'A base :input não existe.',
            'publico.excluir_listas.*.exists' => 'A base :input não existe.',
            'publico.excluir_tags.*.exists' => 'A tag :input não existe.',
            'publico.segment_id.exists' => 'O segmento :input não existe.',
            'publico.campanha_anterior.campaign_id.exists' => 'A campanha :input não existe.',
            'publico.campanha_anterior.status.*.in' => 'Status de destinatário desconhecido: :input.',
            'publico.account_ids.max' => 'No máximo '.self::MAXIMO_DE_CONTAS.' contas por campanha.',
            'publico.account_ids.*.integer' => 'account_id inválido: :input.',
            'publico.account_ids.*.min' => 'account_id inválido: :input.',
        ];
    }
}
