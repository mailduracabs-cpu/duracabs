<?php

namespace App\Filament\Resources\SelfDriveBookingResource\Pages;

use App\Filament\Resources\SelfDriveBookingResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListSelfDriveBookings extends ListRecords
{
    protected static string $resource = SelfDriveBookingResource::class;

    protected static string $view = 'filament.self-drive-bookings.compact-list';

    protected ?string $pollingInterval = '10s';

    public function getTabs(): array
    {
        return [
            'all' => \Filament\Resources\Components\Tab::make('All bookings')
                ->icon('heroicon-o-rectangle-stack'),
            'today' => \Filament\Resources\Components\Tab::make('Today bookings')
                ->icon('heroicon-o-calendar-days')
                ->modifyQueryUsing(fn (\Illuminate\Database\Eloquent\Builder $query) =>
                    \App\Services\SelfDriveBookingShortcuts::apply($query, 'today')),
            'upcoming' => \Filament\Resources\Components\Tab::make('Upcoming bookings')
                ->icon('heroicon-o-calendar')
                ->modifyQueryUsing(fn (\Illuminate\Database\Eloquent\Builder $query) =>
                    \App\Services\SelfDriveBookingShortcuts::apply($query, 'upcoming')),
            'running' => \Filament\Resources\Components\Tab::make('Running bookings')
                ->icon('heroicon-o-truck')
                ->modifyQueryUsing(fn (\Illuminate\Database\Eloquent\Builder $query) =>
                    \App\Services\SelfDriveBookingShortcuts::apply($query, 'running')),
        ];
    }

    protected function getHeaderActions(): array
    {
        return SelfDriveBookingResource::isTransporterPanel()
            ? []
            : [
                Actions\CreateAction::make()
                    ->label('Create Customer Booking')
                    ->icon('heroicon-o-plus-circle'),
            ];
    }
}