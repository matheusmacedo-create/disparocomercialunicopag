<?php

namespace App\Filament\Resources\Campaigns\Pages;

use App\Filament\Resources\Campaigns\CampaignResource;
use App\Filament\Resources\Campaigns\Schemas\CampaignForm;
use App\Services\Campanhas\FluxoDeCampanha;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditCampaign extends EditRecord
{
    protected static string $resource = CampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // A prévia gravada (amostra com nomes/telefones e variáveis) não é do formulário e sairia no snapshot.
        unset($data['simulacao'], $data['aprovacao_hash']);

        return CampaignForm::aoPreencher($data);
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // As contas do público vêm só pela API (sem campo no formulário): editar o resto não as apaga.
        $contas = ((array) ($this->getRecord()->publico ?? []))['account_ids'] ?? null;

        if (filled($contas)) {
            $data['publico'] = ((array) ($data['publico'] ?? [])) + ['account_ids' => $contas];
        }

        return CampaignForm::antesDeGravar($data);
    }

    /** Edição do que define o envio invalida prévia e aprovação: o fluxo decide (volta a rascunho). */
    protected function afterSave(): void
    {
        app(FluxoDeCampanha::class)->aoEditar($this->getRecord()->refresh());
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
