<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Campaign;
use App\Models\Contact;
use App\Models\ContactList;
use App\Models\MessageTemplate;
use App\Models\Segment;
use App\Models\Sender;
use App\Models\Suppression;
use App\Models\Tag;
use App\Services\Campanhas\MontadorDePublico;
use App\Support\Batimentos;
use App\Support\ClientesDaApi;
use App\Support\Telefone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** API v1 (X-API-Key): saúde, supressões compartilhadas, templates, contato mascarado e campanha em rascunho. */
class ApiV1Test extends TestCase
{
    use RefreshDatabase;

    private const CHAVE = 'chave-da-api';

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        config(['disparo.api_key' => self::CHAVE]);
    }

    public function test_sem_chave_configurada_503_e_chave_errada_401(): void
    {
        config(['disparo.api_key' => '']);
        $this->getJson('/api/v1/health', ['X-API-Key' => self::CHAVE])->assertStatus(503);

        config(['disparo.api_key' => self::CHAVE]);
        $this->getJson('/api/v1/health')->assertStatus(401);
        $this->getJson('/api/v1/health', ['X-API-Key' => 'errada'])->assertStatus(401);
    }

    public function test_health_mostra_interruptor_remetentes_campanhas_e_batimentos(): void
    {
        $sender = Sender::factory()->create();
        Campaign::factory()->for($sender)->emAndamento()->create(['nome' => 'Oferta de outubro']);
        Batimentos::registrarAgendador();

        $this->getJson('/api/v1/health', ['X-API-Key' => self::CHAVE])
            ->assertOk()
            ->assertJsonPath('envio_habilitado', true)
            ->assertJsonPath('remetentes_ativos.0.id', $sender->id)
            ->assertJsonPath('remetentes_ativos.0.teto_efetivo', 200)
            ->assertJsonPath('campanhas_em_andamento.0.nome', 'Oferta de outubro')
            ->assertJsonPath('batimentos.agendador_ok', true)
            ->assertJsonPath('batimentos.worker_ok', false);
    }

    public function test_lista_supressoes_desde_uma_data_por_hash(): void
    {
        $antiga = Contact::factory()->create();
        Suppression::suprimir($antiga->telefone, Suppression::MOTIVO_PEDIU_PARA_PARAR, 'resposta');
        Suppression::query()->update(['updated_at' => now()->subDays(3), 'created_at' => now()->subDays(3)]);

        $nova = Contact::factory()->create();
        Suppression::suprimir($nova->telefone, Suppression::MOTIVO_DENUNCIOU, 'resposta');

        $resposta = $this->getJson('/api/v1/suppressions?since='.urlencode(now()->subDay()->toIso8601String()), ['X-API-Key' => self::CHAVE])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.hash', $nova->telefone_hash)
            ->assertJsonPath('data.0.escopo', 'tudo')
            ->assertJsonPath('data.0.motivo', 'denunciou')
            ->assertJsonPath('proximo_since', null);

        $this->assertStringNotContainsString(ltrim($nova->telefone, '+'), $resposta->getContent());

        $this->getJson('/api/v1/suppressions', ['X-API-Key' => self::CHAVE])->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_grava_supressao_por_telefone_e_por_hash(): void
    {
        $contato = Contact::factory()->create();

        $this->postJson('/api/v1/suppressions', ['telefone' => $contato->telefone, 'motivo' => 'historico', 'origem' => 'kyc'], ['X-API-Key' => self::CHAVE])
            ->assertStatus(201)
            ->assertJsonPath('criada', true)
            ->assertJsonPath('hash', $contato->telefone_hash);

        $this->assertSame(Contact::STATUS_OPTOUT, $contato->fresh()->status);
        $this->assertSame('kyc', Suppression::query()->sole()->origem);

        // Repetir não cria de novo.
        $this->postJson('/api/v1/suppressions', ['telefone' => $contato->telefone], ['X-API-Key' => self::CHAVE])->assertOk()->assertJsonPath('criada', false);

        $outro = Contact::factory()->create();
        $hash = Telefone::hash($outro->telefone);
        $this->postJson('/api/v1/suppressions', ['telefone_hash' => $hash, 'escopo' => 'marketing', 'sender_id' => Sender::factory()->create()->id], ['X-API-Key' => self::CHAVE])
            ->assertStatus(201)
            ->assertJsonPath('hash', $hash);

        $this->assertSame(Contact::STATUS_ATIVO, $outro->fresh()->status);
        $this->assertNotNull(Suppression::bloqueia($outro->telefone, Sender::query()->latest('id')->first(), 'MARKETING'));

        $this->postJson('/api/v1/suppressions', ['telefone' => '123'], ['X-API-Key' => self::CHAVE])->assertStatus(422);
        $this->postJson('/api/v1/suppressions', [], ['X-API-Key' => self::CHAVE])->assertStatus(422);
    }

    /** Uma chave por cliente (API_KEYS); a antiga segue como `padrao`; o nome do cliente vira a origem. */
    public function test_chave_por_cliente_identifica_quem_chama(): void
    {
        $marketing = str_repeat('m', 40);
        config(['disparo.api_keys' => 'marketing:'.$marketing.', curta:abc, Errado!:'.str_repeat('x', 40)]);

        $this->getJson('/api/v1/health', ['X-API-Key' => $marketing])->assertOk();
        $this->getJson('/api/v1/health', ['X-API-Key' => self::CHAVE])->assertOk();
        $this->getJson('/api/v1/health', ['X-API-Key' => 'abc'])->assertStatus(401);
        $this->getJson('/api/v1/health', ['X-API-Key' => str_repeat('x', 40)])->assertStatus(401);
        $this->assertSame(['curta', 'Errado!'], ClientesDaApi::ignoradas());

        $a = Contact::factory()->create();
        $b = Contact::factory()->create();
        $this->postJson('/api/v1/suppressions', ['telefone' => $a->telefone], ['X-API-Key' => $marketing])->assertStatus(201);
        $this->postJson('/api/v1/suppressions', ['telefone' => $b->telefone], ['X-API-Key' => self::CHAVE])->assertStatus(201);

        $this->assertSame('marketing', Suppression::query()->where('telefone_hash', $a->telefone_hash)->sole()->origem);
        $this->assertSame('api', Suppression::query()->where('telefone_hash', $b->telefone_hash)->sole()->origem);

        // Só API_KEYS, sem a chave antiga: a API continua ligada.
        config(['disparo.api_key' => '']);
        $this->getJson('/api/v1/health', ['X-API-Key' => $marketing])->assertOk();
        $this->getJson('/api/v1/health', ['X-API-Key' => self::CHAVE])->assertStatus(401);

        config(['disparo.api_keys' => '']);
        $this->getJson('/api/v1/health', ['X-API-Key' => $marketing])->assertStatus(503);
    }

    /** O painel de marketing tem o telefone em claro e não tem o pepper: pergunta quais estão bloqueados. */
    public function test_consulta_bloqueados_por_lista_de_telefones(): void
    {
        Suppression::suprimir('+5521987654321', Suppression::MOTIVO_PEDIU_PARA_PARAR, 'resposta');
        Suppression::suprimir('+5511912345678', Suppression::MOTIVO_PEDIU_PARA_PARAR, 'resposta');
        Suppression::query()->where('telefone_hash', Telefone::hash('+5511912345678'))->update(['liberada_em' => now()]);
        $sender = Sender::factory()->create();
        Suppression::suprimir('+5531999998888', Suppression::MOTIVO_META_MARKETING_STOPPED, 'meta', $sender->id, Suppression::ESCOPO_MARKETING);

        $resposta = $this->postJson('/api/v1/suppressions/consulta', ['telefones' => [
            '(21) 98765-4321',      // bloqueado, com máscara
            '+55 11 91234-5678',    // liberado: não volta
            '5531999998888',        // parou o marketing de um remetente
            '5521912340000',        // sem bloqueio
            '123',                  // inválido
        ]], ['X-API-Key' => self::CHAVE])
            ->assertOk()
            ->assertJsonPath('consultados', 5)
            ->assertJsonPath('invalidos', ['123'])
            ->assertJsonCount(2, 'bloqueados');

        $bloqueados = collect($resposta->json('bloqueados'))->keyBy('telefone');
        $this->assertSame('tudo', $bloqueados['(21) 98765-4321']['escopo']);
        $this->assertNull($bloqueados['(21) 98765-4321']['sender_id']);
        $this->assertSame('marketing', $bloqueados['5531999998888']['escopo']);
        $this->assertSame($sender->id, $bloqueados['5531999998888']['sender_id']);

        $this->postJson('/api/v1/suppressions/consulta', ['telefones' => array_fill(0, 1001, '5521912340000')], ['X-API-Key' => self::CHAVE])->assertStatus(422);
        $this->postJson('/api/v1/suppressions/consulta', ['telefones' => []], ['X-API-Key' => self::CHAVE])->assertStatus(422);
    }

    public function test_templates_do_remetente_e_contato_mascarado(): void
    {
        $sender = Sender::factory()->create();
        MessageTemplate::factory()->for($sender)->create();

        $this->getJson('/api/v1/senders/'.$sender->id.'/templates', ['X-API-Key' => self::CHAVE])
            ->assertOk()
            ->assertJsonPath('data.0.nome', 'oferta_maquininha_v1')
            ->assertJsonPath('data.0.categoria', 'MARKETING')
            ->assertJsonPath('data.0.enviavel', true)
            ->assertJsonPath('data.0.variaveis_do_corpo', ['1']);
        $this->getJson('/api/v1/senders/999/templates', ['X-API-Key' => self::CHAVE])->assertStatus(404);

        $contato = Contact::factory()->create(['telefone' => '+5521998765432', 'nome' => 'Maria Segredo']);
        $resposta = $this->getJson('/api/v1/contacts/'.urlencode('+5521998765432'), ['X-API-Key' => self::CHAVE])
            ->assertOk()
            ->assertJsonPath('id', $contato->id)
            ->assertJsonPath('telefone', '+55 21 9****-5432')
            ->assertJsonPath('status', 'ativo')
            ->assertJsonPath('consentimento.registrado', true);
        $this->assertStringNotContainsString('Segredo', $resposta->getContent());
        $this->assertStringNotContainsString('998765432', $resposta->getContent());

        $this->getJson('/api/v1/contacts/5521977776666', ['X-API-Key' => self::CHAVE])->assertStatus(404);
        $this->getJson('/api/v1/contacts/12', ['X-API-Key' => self::CHAVE])->assertStatus(422);
    }

    public function test_cria_campanha_em_rascunho_sem_criador_e_consulta(): void
    {
        $sender = Sender::factory()->create();
        $base = ContactList::factory()->create();

        $resposta = $this->postJson('/api/v1/campaigns', [
            'nome' => 'Oferta via MCP',
            'sender_id' => $sender->id,
            'template_nome' => 'oferta_maquininha_v1',
            'variaveis' => ['corpo' => ['{{primeiro_nome|tudo bem}}']],
            'publico' => ['listas' => [$base->id]],
            'status' => 'aprovada',
        ], ['X-API-Key' => self::CHAVE])
            ->assertStatus(201)
            ->assertJsonPath('status', Campaign::STATUS_RASCUNHO)
            ->assertJsonPath('objetivo', Campaign::OBJETIVO_OFERTAR)
            ->assertJsonPath('template_idioma', 'pt_BR');

        $campanha = Campaign::query()->find($resposta->json('id'));
        $this->assertNull($campanha->criado_por);
        $this->assertSame(Campaign::STATUS_RASCUNHO, $campanha->status);
        $this->assertSame('criada', $campanha->events()->sole()->evento);

        $this->getJson('/api/v1/campaigns/'.$campanha->id, ['X-API-Key' => self::CHAVE])
            ->assertOk()
            ->assertJsonPath('nome', 'Oferta via MCP')
            ->assertJsonPath('totais.destinatarios', 0)
            ->assertJsonPath('previa', null);

        $this->getJson('/api/v1/campaigns/999', ['X-API-Key' => self::CHAVE])->assertStatus(404);
        $this->postJson('/api/v1/campaigns', ['nome' => 'x'], ['X-API-Key' => self::CHAVE])->assertStatus(422);
    }

    /**
     * O montador ignora chave que não conhece: `base` no lugar de `listas` ou `excluir_base` no lugar de
     * `excluir_listas` passariam calados. A API recusa e diz qual chave (integração do painel de marketing).
     */
    public function test_publico_com_chave_desconhecida_e_recusado(): void
    {
        $sender = Sender::factory()->create();
        $base = ContactList::factory()->create();

        $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, ['base' => [$base->id]]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['publico' => 'Chave desconhecida no público: base']);

        $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, ['listas' => [$base->id], 'excluir_base' => [$base->id]]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['publico' => 'excluir_base']);

        $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, ['campanha_anterior' => ['campanha' => 1]]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['publico' => 'campanha_anterior.campanha']);

        // Lista JSON no lugar do objeto: as chaves viram 0, 1...
        $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, [$base->id]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['publico' => 'Chave desconhecida no público: 0']);

        $this->assertSame(0, Campaign::query()->count());
    }

    public function test_publico_so_com_exclusao_ou_com_referencia_inexistente_e_recusado(): void
    {
        $sender = Sender::factory()->create();
        $base = ContactList::factory()->create();
        $tag = Tag::query()->create(['nome' => 'vip']);

        $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, ['excluir_listas' => [$base->id], 'excluir_tags' => [$tag->id]]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['publico' => 'Defina o público']);

        $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, ['listas' => [$base->id, 999]]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['publico.listas.1' => 'A base 999 não existe.']);

        $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, ['segment_id' => 999]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['publico.segment_id' => 'O segmento 999 não existe.']);

        $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, ['listas' => [$base->id], 'excluir_tags' => [999]]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['publico.excluir_tags.0' => 'A tag 999 não existe.']);

        $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, ['campanha_anterior' => ['campaign_id' => 999, 'status' => ['sumiu']]]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['publico.campanha_anterior.campaign_id', 'publico.campanha_anterior.status.0']);

        $this->assertSame(0, Campaign::query()->count());
    }

    /** O público válido é gravado limpo, como o painel grava: ids inteiros, sem repetição, sem vazios. */
    public function test_publico_valido_e_gravado_limpo_e_sem_publico_continua_rascunho(): void
    {
        $sender = Sender::factory()->create();
        $base = ContactList::factory()->create();
        $tag = Tag::query()->create(['nome' => 'vip']);
        $segmento = Segment::query()->create(['nome' => 'Com tag vip', 'regras' => ['tags' => [$tag->id]]]);

        $id = $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, [
            'listas' => [(string) $base->id, $base->id],
            'segment_id' => $segmento->id,
            'excluir_tags' => [$tag->id],
            'excluir_listas' => [],
        ]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(201)
            ->json('id');

        $this->assertSame(
            ['listas' => [$base->id], 'excluir_tags' => [$tag->id], 'segment_id' => $segmento->id],
            Campaign::query()->find($id)->publico,
        );

        // Sem público o rascunho continua aceito: o validador da prévia cobra antes de aprovar.
        $semPublico = $this->campanhaComPublico($sender, []);
        unset($semPublico['publico']);
        $this->postJson('/api/v1/campaigns', $semPublico, ['X-API-Key' => self::CHAVE])
            ->assertStatus(201)
            ->assertJsonPath('publico', null);
    }

    /** A mesma Idempotency-Key do mesmo cliente devolve a campanha já criada; corpo diferente é 409. */
    public function test_idempotency_key_nao_cria_campanha_em_dobro(): void
    {
        $sender = Sender::factory()->create();
        $base = ContactList::factory()->create();
        $corpo = $this->campanhaComPublico($sender, ['listas' => [$base->id]]);
        $cabecalhos = ['X-API-Key' => self::CHAVE, 'Idempotency-Key' => 'rascunho-123'];

        $id = $this->postJson('/api/v1/campaigns', $corpo, $cabecalhos)->assertStatus(201)->json('id');

        // A mesma chamada, com as chaves do corpo em outra ordem: devolve a mesma campanha.
        $this->postJson('/api/v1/campaigns', array_reverse($corpo, true), $cabecalhos)
            ->assertOk()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('id', $id);

        $this->postJson('/api/v1/campaigns', ['nome' => 'Outra'] + $corpo, $cabecalhos)->assertStatus(409);
        $this->assertSame(1, Campaign::query()->count());
        $this->assertSame('padrao', Campaign::query()->sole()->api_cliente);

        // A mesma chave vinda de outro cliente é outra campanha.
        $marketing = str_repeat('m', 40);
        config(['disparo.api_keys' => 'marketing:'.$marketing]);
        $this->postJson('/api/v1/campaigns', $corpo, ['X-API-Key' => $marketing, 'Idempotency-Key' => 'rascunho-123'])
            ->assertStatus(201)
            ->assertJsonPath('api_cliente', 'marketing');

        // Sem a chave, cada chamada cria uma campanha.
        $this->postJson('/api/v1/campaigns', $corpo, ['X-API-Key' => self::CHAVE])->assertStatus(201);
        $this->assertSame(3, Campaign::query()->count());

        $this->postJson('/api/v1/campaigns', $corpo, ['X-API-Key' => self::CHAVE, 'Idempotency-Key' => str_repeat('k', 101)])->assertStatus(422);
    }

    /**
     * Público por account_id: conta com contato entra direto; conta sem contato vem do KYC (telefone e nome)
     * e vira contato; a que não pode receber fica em publico_rejeitados com o motivo.
     */
    public function test_publico_por_account_id_cria_contatos_do_kyc_e_registra_rejeitadas(): void
    {
        config(['disparo.unicoapi.contas_endpoint' => 'https://kyc.test/api/disparo/contas', 'disparo.unicoapi.sellers_key' => 'chave-do-kyc']);
        Http::swap(new HttpFactory);
        Http::fake(['kyc.test/*' => Http::response([
            'data' => [
                ['account_id' => 20, 'telefone' => '5521987650020', 'nome' => 'ana souza'],
                ['account_id' => 30, 'telefone' => null, 'nome' => 'Sem Telefone'],
                ['account_id' => 99, 'telefone' => '5521987650099', 'nome' => 'Não pedida'],
            ],
            'rejeitadas' => [['account_id' => 40, 'motivo' => 'conta_bloqueada']],
        ])]);

        $sender = Sender::factory()->create();
        $existente = Contact::factory()->create();
        $existente->account_id = '10';
        $existente->save();

        $resposta = $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, ['account_ids' => [10, 20, 30, 40, 50, '20']]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(201)
            ->assertJsonPath('publico.account_ids', ['10', '20', '30', '40', '50']);

        $this->assertEqualsCanonicalizing([
            ['account_id' => '30', 'motivo' => 'conta_sem_telefone'],
            ['account_id' => '40', 'motivo' => 'conta_bloqueada'],
            ['account_id' => '50', 'motivo' => 'conta_nao_encontrada'],
        ], $resposta->json('publico_rejeitados'));

        // Só as contas sem contato foram ao KYC, com a chave dos sellers.
        Http::assertSent(fn ($request): bool => str_contains(urldecode($request->url()), 'ids=20,30,40,50')
            && $request->header('X-API-Key') === ['chave-do-kyc']);

        $novo = Contact::query()->where('account_id', '20')->sole();
        $this->assertSame('+5521987650020', $novo->telefone);
        $this->assertSame('unicopag', $novo->origem);
        $this->assertSame('cliente_ativo', $novo->consentimento_origem);
        $this->assertFalse(Contact::query()->where('account_id', '99')->exists());

        $campanha = Campaign::query()->findOrFail($resposta->json('id'));
        $this->assertEqualsCanonicalizing(['10', '20'], app(MontadorDePublico::class)->queryDoPublico($campanha)->pluck('account_id')->all());
    }

    public function test_publico_por_account_id_com_kyc_fora_do_ar_nao_cria_nada(): void
    {
        config(['disparo.unicoapi.contas_endpoint' => 'https://kyc.test/api/disparo/contas', 'disparo.unicoapi.sellers_key' => 'chave-do-kyc']);
        Http::swap(new HttpFactory);
        Http::fake(['kyc.test/*' => Http::response(['message' => 'erro'], 500)]);
        $sender = Sender::factory()->create();

        $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, ['account_ids' => [20]]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(503);
        $this->assertSame(0, Campaign::query()->count());
        $this->assertSame(0, Contact::query()->count());

        // Sem a rota do KYC configurada, a conta sem contato é rejeitada e a campanha é criada.
        config(['disparo.unicoapi.contas_endpoint' => null]);
        $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, ['account_ids' => [20]]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(201)
            ->assertJsonPath('publico_rejeitados.0.motivo', 'conta_nao_encontrada');

        $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, ['account_ids' => range(1, 1001)]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['publico.account_ids' => 'No máximo 1000 contas']);
        $this->postJson('/api/v1/campaigns', $this->campanhaComPublico($sender, ['account_ids' => ['abc']]), ['X-API-Key' => self::CHAVE])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['publico.account_ids.0']);
    }

    /**
     * @param  array<array-key, mixed>  $publico
     * @return array<string, mixed>
     */
    private function campanhaComPublico(Sender $sender, array $publico): array
    {
        return [
            'nome' => 'Recuperação pelo painel de marketing',
            'sender_id' => $sender->id,
            'objetivo' => Campaign::OBJETIVO_RECUPERAR,
            'template_nome' => 'recuperacao_v1',
            'publico' => $publico,
        ];
    }
}
