<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Services\Campanhas\PublicoDaCampanha;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as Validacao;

/**
 * Campanhas pela API (MCP): só o que não fura o quatro olhos (KB 2.2).
 *
 *  - POST /api/v1/campaigns  cria um RASCUNHO com os campos do $fillable (`criado_por` nulo: a API não é
 *    uma pessoa); prévia, aprovação, início, pausa e cancelamento continuam SÓ no painel, por gente com
 *    `manage campaigns`/`approve campaigns` - uma chave de API não aprova nem dispara nada. O `publico`,
 *    quando vem, é conferido ({@see PublicoDaCampanha}): só chaves conhecidas, bases, tags, segmento e
 *    campanha que existem, e pelo menos uma inclusão; grava a versão limpa, como o painel;
 *  - GET  /api/v1/campaigns/{id}  status, totais e a última prévia (sem a amostra de contatos: tem nome).
 */
final class CampaignsController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validador = Validator::make($request->all(), [
            'nome' => ['required', 'string', 'max:255'],
            'sender_id' => ['required', 'integer', Rule::exists('senders', 'id')],
            'objetivo' => ['nullable', Rule::in(array_keys(Campaign::objetivoLabels()))],
            'template_nome' => ['required', 'string', 'max:512'],
            'template_idioma' => ['nullable', 'string', 'max:10'],
            'prioridade' => ['nullable', 'integer', 'between:1,9'],
            'variaveis' => ['nullable', 'array'],
            'regras' => ['nullable', 'array'],
            'agendada_para' => ['nullable', 'date'],
            'observacoes' => ['nullable', 'string', 'max:5000'],
        ] + PublicoDaCampanha::regras(), PublicoDaCampanha::mensagens());

        // Chave que o montador não lê seria ignorada sem aviso: `excluir_base` no lugar de
        // `excluir_listas` deixaria passar quem devia sair do público. Recusa aqui, com o nome dela.
        $validador->after(function (Validacao $v) use ($request): void {
            $publico = $request->input('publico');

            if (! is_array($publico) || $publico === []) {
                return;
            }

            if (($desconhecidas = PublicoDaCampanha::chavesDesconhecidas($publico)) !== []) {
                $v->errors()->add('publico', 'Chave desconhecida no público: '.implode(', ', $desconhecidas).'. Use só '.implode(', ', PublicoDaCampanha::CHAVES).'.');
            } elseif (! PublicoDaCampanha::temInclusao($publico)) {
                $v->errors()->add('publico', 'Defina o público: pelo menos uma base (listas), um segmento (segment_id) ou uma campanha anterior (campanha_anterior.campaign_id).');
            }
        });

        $dados = $validador->validate();
        $dados['publico'] = filled($dados['publico'] ?? null) ? PublicoDaCampanha::limpar((array) $dados['publico']) : null;

        $campanha = Campaign::query()->create(array_filter($dados, fn ($v): bool => $v !== null) + [
            'objetivo' => Campaign::OBJETIVO_OFERTAR,
            'template_idioma' => 'pt_BR',
            'prioridade' => 5,
        ]);
        $campanha->registrarEvento('criada', ['via' => 'api'], null);

        return response()->json($this->representar($campanha->refresh()), 201);
    }

    public function show(int $id): JsonResponse
    {
        $campanha = Campaign::query()->find($id);

        if ($campanha === null) {
            return response()->json(['error' => 'Campanha não encontrada.'], 404);
        }

        return response()->json($this->representar($campanha));
    }

    /** @return array<string, mixed> */
    private function representar(Campaign $campanha): array
    {
        $previa = $campanha->simulacao;

        if (is_array($previa)) {
            unset($previa['amostra']);
        }

        return [
            'id' => $campanha->id,
            'nome' => $campanha->nome,
            'status' => $campanha->status,
            'status_label' => Campaign::statusLabels()[$campanha->status] ?? $campanha->status,
            'objetivo' => $campanha->objetivo,
            'sender' => ['id' => $campanha->sender_id, 'nome' => $campanha->sender?->nome],
            'template_nome' => $campanha->template_nome,
            'template_idioma' => $campanha->template_idioma,
            'template_categoria' => $campanha->template_categoria,
            'prioridade' => $campanha->prioridade,
            'variaveis' => $campanha->variaveis,
            'publico' => $campanha->publico,
            'regras' => $campanha->regras,
            'agendada_para' => $campanha->agendada_para?->toIso8601String(),
            'totais' => [
                'destinatarios' => $campanha->total_destinatarios,
                'enviados' => $campanha->enviados,
                'entregues' => $campanha->entregues,
                'lidos' => $campanha->lidos,
                'respondidos' => $campanha->respondidos,
                'falhas' => $campanha->falhas,
                'pulados' => $campanha->pulados,
            ],
            'previa' => $previa,
            'previa_atual' => $campanha->previaAtual(),
            'custo_estimado' => $campanha->custo_estimado,
            'tranches_enviadas' => $campanha->tranches_enviadas,
            'tranche_aguardando_ate' => $campanha->tranche_aguardando_ate?->toIso8601String(),
            'aprovado_em' => $campanha->aprovado_em?->toIso8601String(),
            'iniciada_em' => $campanha->iniciada_em?->toIso8601String(),
            'concluida_em' => $campanha->concluida_em?->toIso8601String(),
            'pausada_motivo' => $campanha->pausada_motivo,
            'criada_em' => $campanha->created_at?->toIso8601String(),
            'acoes_pela_api' => 'Aprovar, iniciar, pausar e cancelar ficam fora da API: quatro olhos só no painel.',
        ];
    }
}
