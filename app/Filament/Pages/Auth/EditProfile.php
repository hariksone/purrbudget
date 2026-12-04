<?php

namespace App\Filament\Pages\Auth;

use App\Services\Currency\CurrencyExchangeService;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;

class EditProfile extends BaseEditProfile
{
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getNameFormComponent(),
                $this->getEmailFormComponent(),
                Select::make('base_currency')
                    ->label(__('budget.profile.base_currency'))
                    ->helperText(__('budget.profile.base_currency_help'))
                    ->options(CurrencyExchangeService::supportedBaseCurrencies())
                    ->default('UAH')
                    ->in(array_keys(CurrencyExchangeService::supportedBaseCurrencies()))
                    ->required(),
                $this->getPasswordFormComponent(),
                $this->getPasswordConfirmationFormComponent(),
                $this->getCurrentPasswordFormComponent(),
            ]);
    }
}
