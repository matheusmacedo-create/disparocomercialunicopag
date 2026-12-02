<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ApiKeyMiddleware;
use App\Models\Campaign;
use App\Services\Campanhas\ContasDoPublico;
use App\Services\Campanhas\PublicoDaCampanha;
use App\Services\Unicopag\UnicopagException;
use Illuminate\Database\UniqueConstraintViolationException;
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
 *    campanha que existem, e pelo menos uma inclusão; grava a versão limpa, como o painel. `account_ids`
 *    (até 1.000) monta o público por conta: a conta sem contato ganha um a partir do KYC
 *    ({@see ContasDoPublico}) e a que não pode receber fica em `publico_rejeitados`, com o motivo. O header
 *    `Idempotency-Key` (por cliente da API) devolve a campanha já criada em vez de criar outra;
 *  - GET  /api/v1/campaigns/{id}  status, totais e a última prévia (sem a amostra de contatos: tem nome).
 */
final class CampaignsController extends Controller
{
    public function store(Request $request, ContasDoPublico $contasDoPublico): JsonResponse
    {
        $cliente = ApiKeyMiddleware::cliente($request);
        $chave = trim((string) $request->header('Idempotency-Key'));

        if (mb_strlen($chave) > 100) {
            return response()->json(['message' => 'Idempotency-Key com mais de 100 caracteres.', 'errors' => ['idempotency_key' => ['Idempotency-Key com mais de 100 caracteres.']]], 422);
        }

        $hash = self::hashDoCorpo($request->all());

        if ($chave !== '' && ($repetida = $this->repetida($cliente, $chave, $hash)) !== null) {
            return $repetida;
        }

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
                $v->errors()->add('publico', 'Defina o público: pelo menos uma base (listas), um segmento (segment_id), uma campanha anterior (campanha_anterior.campaign_id) ou contas (account_ids).');
            }
        });

        $dados = $validador->validate();
        $dados['publico'] = filled($dados['publico'] ?? null) ? PublicoDaCampanha::limpar((array) $dados['publico']) : null;

        // Público por account_id: a conta sem contato ganha um a partir do KYC; a que não pode receber
        // campanha fica em `publico_rejeitados`, com o motivo, para a prévia contar.
        $rejeitadas = [];

        if (($contas = PublicoDaCampanha::contas((array) ($dados['publico'] ?? []))) !== []) {
            try {
                $rejeitadas = $contasDoPublico->resolver($contas);
            } catch (UnicopagException $e) {
                report($e);

                return response()->json(['error' => 'Não foi possível consultar as contas no KYC agora. Nada foi criado: tente de novo.'], 503);
            }
        }

        $campanha = new Campaign(array_filter($dados, fn ($v): bool => $v !== null) + [
            'objetivo' => Campaign::OBJETIVO_OFERTAR,
            'template_idioma' => 'pt_BR',
            'prioridade' => 5,
        ]);
        $campanha->forceFill([
            'api_cliente' => $cliente,
            'idempotencia_chave' => $chave !== '' ? $chave : null,
            'idempotencia_hash' => $chave !== '' ? $hash : null,
            'publico_rejeitados' => $rejeitadas !== [] ? $rejeitadas : null,
        ]);

        try {
            $campanha->save();
        } catch (UniqueConstraintViolationException $e) {
            // Duas chamadas com a mesma chave ao mesmo tempo: a outra gravou primeiro.
            return $this->repetida($cliente, $chave, $hash) ?? throw $e;
        }

        $campanha->registrarEvento('criada', ['via' => 'api', 'cliente' => $cliente], null);

        return response()->json($this->representar($campanha->refresh()), 201);
    }

    /**
     * A campanha que este cliente já criou com esta Idempotency-Key: a mesma resposta (200, header
     * `Idempotent-Replayed`), ou 409 quando o corpo é outro.
     */
    private function repetida(string $cliente, string $chave, string $hash): ?JsonResponse
    {
        $existente = Campaign::query()->where('api_cliente', $cliente)->where('idempotencia_chave', $chave)->first();

        if ($existente === null) {
            return null;
        }

        if (! hash_equals((string) $existente->idempotencia_hash, $hash)) {
            return response()->json(['error' => 'Esta Idempotency-Key já foi usada com outro corpo. Use uma chave nova para outra campanha.'], 409);
        }

        return response()->json($this->representar($existente), 200)->header('Idempotent-Replayed', 'true');
    }

    /** Hash do corpo com as chaves dos objetos em ordem (a mesma campanha em outra ordem é a mesma). */
    private static function hashDoCorpo(array $corpo): string
    {
        $ordenar = function (mixed $valor) use (&$ordenar): mixed {
            if (! is_array($valor)) {
                return $valor;
            }

            if (! array_is_list($valor)) {
                ksort($valor);
            }

            return array_map($ordenar, $valor);
        };

        return hash('sha256', (string) json_encode($ordenar($corpo), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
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
            // Contas do público por account_id que não viraram contato: [{account_id, motivo}].
            'publico_rejeitados' => $campanha->publico_rejeitados ?? [],
            'api_cliente' => $campanha->api_cliente,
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
