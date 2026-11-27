<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use App\Filament\Pages\PartnerMarketplaceConsole;
use App\Models\Order;
use App\Services\OrderTaxiSathiPoster as Poster;
use Filament\Actions\Action as PageAction;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\Action as TableAction;

/**
 * "Post" button: publishes a with-driver booking to the Taxi Sathi partner marketplace.
 * Used in the bookings list (row) and on the booking view/edit pages.
 */
class PostToTaxiSathi
{
    public static function table(): TableAction
    {
        return self::configure(TableAction::make('post_to_taxi_sathi'))->button()->size('sm');
    }

    /** For ViewRecord / EditRecord header actions (Filament injects the page record as $record). */
    public static function page(): PageAction
    {
        return self::configure(PageAction::make('post_to_taxi_sathi'));
    }

    private static function canUse(): bool
    {
        $user = auth()->user();
        return $user && method_exists($user, 'hasRole') && $user->hasRole('Admin');
    }

    /**
     * @template T of TableAction|PageAction
     * @param T $action
     * @return T
     */
    private static function configure($action)
    {
        return $action
            ->label(fn (Order $record) => Poster::activePost($record) ? 'Posted' : 'Post')
            ->icon(fn (Order $record) => Poster::activePost($record) ? 'heroicon-o-check-badge' : 'heroicon-o-megaphone')
            ->color(fn (Order $record) => Poster::activePost($record) ? 'success' : 'warning')
            ->tooltip(fn (Order $record) => ($post = Poster::activePost($record))
                ? 'Already on Taxi Sathi (post #' . $post->id . ', ' . $post->status . ')' : 'Post this booking to Taxi Sathi')
            ->visible(fn (Order $record) => self::canUse() && Poster::isPostable($record))
            ->disabled(fn (Order $record) => (bool) Poster::activePost($record))
            ->modalHeading('Post booking to Taxi Sathi')
            ->modalDescription('Vendors in the Taxi Sathi app will see this booking and can send quotes. Customer name, mobile and payment details are not shared.')
            ->modalSubmitActionLabel('Post to Taxi Sathi')
            ->fillForm(fn (Order $record): array => Poster::defaults(self::fresh($record)))
            ->form([
                Forms\Components\Select::make('vendor_id')
                    ->label('Post as vendor')
                    ->options(fn (): array => Poster::vendorOptions())
                    ->searchable()->required()
                    ->helperText('The vendor account that owns this post in Taxi Sathi (normally your own Duracabs vendor account).'),
                Forms\Components\Grid::make(2)->schema([
                    Forms\Components\Select::make('trip_type')
                        ->label('Trip type')
                        ->options(['one_way' => 'One Way', 'round_trip' => 'Round Trip'])
                        ->required()->live()->native(false),
                    Forms\Components\TextInput::make('vehicle_class')
                        ->label('Vehicle / taxi type')->required()->maxLength(80),
                    Forms\Components\TextInput::make('pickup_city')
                        ->label('Pickup city')->required()->maxLength(150),
                    Forms\Components\TextInput::make('drop_city')
                        ->label('Drop city')->required()->maxLength(150),
                    Forms\Components\DateTimePicker::make('pickup_at')
                        ->label('Pickup date & time')->required()->seconds(false)->native(false),
                    Forms\Components\TextInput::make('total_days')
                        ->label('Total days')->numeric()->minValue(1)->maxValue(365)
                        ->visible(fn (Get $get): bool => $get('trip_type') === 'round_trip')
                        ->required(fn (Get $get): bool => $get('trip_type') === 'round_trip'),
                    Forms\Components\TextInput::make('asking_amount')
                        ->label('Amount shown to vendors (₹)')->numeric()->minValue(1)->required()
                        ->helperText('Pre-filled from the partner offer amount if set. Not the customer fare unless you enter it.'),
                ]),
                Forms\Components\Textarea::make('notes')->label('Notes for vendors')->rows(3)->maxLength(2000),
                Forms\Components\Toggle::make('whatsapp_groups')
                    ->label('Also send to WhatsApp booking groups')->default(false),
            ])
            ->action(function (array $data, Order $record): void {
                $order = self::fresh($record);
                $postId = Poster::post($order, $data, auth()->id());
                Notification::make()
                    ->title('Posted to Taxi Sathi')
                    ->body('Marketplace post #' . $postId . ' is live for vendors.')
                    ->success()
                    ->actions(class_exists(PartnerMarketplaceConsole::class) ? [
                        \Filament\Notifications\Actions\Action::make('open')->label('Open marketplace')
                            ->url(PartnerMarketplaceConsole::getUrl())->openUrlInNewTab(),
                    ] : [])
                    ->send();
            });
    }

    private static function fresh(Order $record): Order
    {
        return $record->fresh() ?? $record;
    }
}
