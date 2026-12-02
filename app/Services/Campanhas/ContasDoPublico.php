<?php

declare(strict_types=1);

namespace App\Services\Campanhas;

use App\Models\Contact;
use App\Models\Suppression;
use App\Services\Unicopag\UnicopagClient;
use App\Services\Unicopag\UnicopagException;

/**
 * Público por account_id (API de campanhas, pedido do painel de marketing de 01/12/2026): garante que cada
 * conta pedida tenha contato no Disparo, para o {@see MontadorDePublico} achar pelo `account_id`.
 *
 *  - conta que já tem contato: nada a fazer (as guardas do envio decidem, como para qualquer contato);
 *  - conta sem contato: o KYC (`GET /api/disparo/contas`) diz telefone e nome de quem pode receber campanha
 *    e o motivo das demais; o contato nasce como o da base de sellers (origem unicopag, consentimento
 *    `cliente_ativo` pela relação contratual). O painel manda só o account_id, nunca telefone;
 *  - o que não vira contato volta em `rejeitadas` ({account_id, motivo}) para a prévia contar.
 *
 * Telefone que já pediu para parar vira contato e continua bloqueado pela supressão (a guarda é pelo
 * telefone). Telefone anonimizado (direito de exclusão) não volta a ser vinculado a uma conta.
 */
final class ContasDoPublico
{
    public const NAO_ENCONTRADA = 'conta_nao_encontrada';

    public const SEM_TELEFONE = 'conta_sem_telefone';

    public const ANONIMIZADA = 'contato_anonimizado';

    public function __construct(private readonly UnicopagClient $unicopag) {}

    /**
     * @param  list<string>  $contas
     * @return list<array{account_id: string, motivo: string}> as que não viraram contato
     *
     * @throws UnicopagException quando o KYC está configurado e não responde: a campanha não é criada
     */
    public function resolver(array $contas): array
    {
        $contas = array_values(array_unique(array_map('strval', $contas)));
        $existentes = Contact::query()->whereIn('account_id', $contas)->distinct()->pluck('account_id')->map(fn ($id): string => (string) $id)->all();
        $faltantes = array_values(array_diff($contas, $existentes));

        if ($faltantes === []) {
            return [];
        }

        if (! $this->unicopag->contasConfigurado()) {
            return array_map(fn (string $id): array => ['account_id' => $id, 'motivo' => self::NAO_ENCONTRADA], $faltantes);
        }

        $resposta = $this->unicopag->contas($faltantes);
        $rejeitadas = [];
        $vistas = [];

        foreach ($resposta['contas'] as $conta) {
            if (! in_array($conta['account_id'], $faltantes, true) || isset($vistas[$conta['account_id']])) {
                continue;
            }

            $vistas[$conta['account_id']] = true;
            $motivo = $conta['telefone'] === null ? self::SEM_TELEFONE : $this->gravar($conta['account_id'], $conta['telefone'], $conta['nome']);

            if ($motivo !== null) {
                $rejeitadas[] = ['account_id' => $conta['account_id'], 'motivo' => $motivo];
            }
        }

        foreach ($resposta['rejeitadas'] as $rejeitada) {
            if (in_array($rejeitada['account_id'], $faltantes, true) && ! isset($vistas[$rejeitada['account_id']])) {
                $vistas[$rejeitada['account_id']] = true;
                $rejeitadas[] = $rejeitada;
            }
        }

        foreach ($faltantes as $id) {
            if (! isset($vistas[$id])) {
                $rejeitadas[] = ['account_id' => $id, 'motivo' => self::NAO_ENCONTRADA];
            }
        }

        return $rejeitadas;
    }

    /** Cria ou vincula o contato da conta; devolve o motivo quando não pode. */
    private function gravar(string $accountId, string $telefone, ?string $nome): ?string
    {
        $contato = Contact::query()->where('telefone', $telefone)->first();

        if ($contato === null && Suppression::bloqueia($telefone, null, null) === Suppression::MOTIVO_ANONIMIZADO) {
            return self::ANONIMIZADA;
        }

        if ($contato?->anonimizado()) {
            return self::ANONIMIZADA;
        }

        $contato ??= new Contact([
            'telefone' => $telefone,
            'origem' => 'unicopag',
            'tipo' => 'cliente',
            'status' => Contact::STATUS_ATIVO,
            'atributos' => [],
        ]);

        $contato->atualizarNome($nome, 'unicoapi');
        $contato->account_id = mb_substr($accountId, 0, 64);

        if (blank($contato->consentimento_origem)) {
            $contato->fill([
                'consentimento_origem' => 'cliente_ativo',
                'consentimento_em' => now(),
                'consentimento_canal' => 'kyc',
                'consentimento_detalhes' => 'conta '.$accountId.' aprovada na ÚnicoPag (relação contratual)',
            ]);
        }

        $contato->save();

        return null;
    }
}
