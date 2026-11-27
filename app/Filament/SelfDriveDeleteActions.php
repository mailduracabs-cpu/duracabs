<?php

namespace App\Filament;

use App\Services\SelfDriveDeletionApproval;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Actions;
use Filament\Forms\Components\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\DeleteAction as TableDeleteAction;
use Filament\Tables\Actions\DeleteBulkAction;
use Illuminate\Validation\ValidationException;

class SelfDriveDeleteActions
{
    public static function configure(DeleteAction|TableDeleteAction|DeleteBulkAction $action): DeleteAction|TableDeleteAction|DeleteBulkAction
    {
        return $action
            ->visible(fn (): bool => auth()->user()?->isAdmin() === true)
            ->modalDescription('Send an OTP to the configured Admin mobile, then enter it to approve deletion.')
            ->form(fn ($action): array => self::form(self::ids($action)))
            ->using(function (array $data, $action): bool {
                app(SelfDriveDeletionApproval::class)->delete(
                    self::ids($action),
                    auth()->user(), (string) ($data['otp'] ?? ''), (string) ($data['verification_id'] ?? ''),
                );

                return true;
            });
    }

    private static function ids(DeleteAction|TableDeleteAction|DeleteBulkAction $action): array
    {
        return $action instanceof DeleteBulkAction
            ? $action->getRecords()->modelKeys()
            : [$action->getRecord()->getKey()];
    }

    private static function form(array $ids): array
    {
        return [
            Textarea::make('reason')->label('Deletion reason')->required()->maxLength(250),
            Hidden::make('verification_id'),
            Actions::make([
                Action::make('send_admin_delete_otp')
                    ->label('Send Admin OTP')
                    ->action(function (Get $get, Set $set) use ($ids): void {
                        $result = app(SelfDriveDeletionApproval::class)->request($ids, auth()->user(), (string) $get('reason'));
                        if (!($result['status'] ?? false)) {
                            throw ValidationException::withMessages(['otp' => $result['message'] ?? 'Unable to send Admin OTP.']);
                        }
                        $set('verification_id', $result['verification_id']);
                        Notification::make()->title('Admin OTP sent')
                            ->body('Sent to '.($result['mobile'] ?? 'the configured Admin mobile').'. Valid for five minutes.')
                            ->success()->send();
                    }),
            ]),
            TextInput::make('otp')->label('Admin OTP')->required()
                ->rules(['regex:/^[0-9]{4}$/'])->maxLength(4)
                ->inputMode('numeric')->autocomplete('one-time-code'),
        ];
    }
}
