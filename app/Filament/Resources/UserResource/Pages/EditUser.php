<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Http\Controllers\Api\V1\CustomerKycController;
use App\Models\CustomerKycProfile;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Illuminate\Support\HtmlString;
use App\Services\WhatsAppService;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;


    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('customer_kyc')
                ->label('Review customer KYC')
                ->visible(fn (): bool => config('customer_kyc.enabled') && (bool) auth()->user()?->isAdmin()
                    && ($this->record->isKycApproved() || CustomerKycProfile::whereKey($this->record->id)->exists()))
                ->form(fn (): array => $this->customerKycFields())
                ->action(function (array $data): void {
                    $action = $data['action'];
                    abort_unless(in_array($action, ['approve', 'reject', 'reset'], true), 422);
                    abort_if($action === 'approve' && !($data['verified_documents'] ?? false), 422);
                    abort_if($action !== 'approve' && blank($data['reason'] ?? null), 422);
                    app(CustomerKycController::class)->adminReview(auth()->user(), $this->record, $action, $data['reason'] ?? '');
                    $this->record->refresh();
                    Notification::make()->title('Customer KYC updated')->success()->send();
                }),
            Actions\DeleteAction::make(),
        ];
    }

    private function customerKycFields(): array
    {
        $row = CustomerKycProfile::find($this->record->id);
        $pending = $row?->state === 'pending_review' && $row->method === 'manual';
        $fields = [Placeholder::make('profile_state')->label('KYC status')
            ->content(
                $this->record->isKycApproved()
                    ? 'Fully Verified'
                    : (!empty($row?->evidence['aadhaar_verified'])
                        ? 'Aadhaar Verified ✓ | Driving Licence Pending'
                        : str_replace('_', ' ', $row?->state ?? 'not verified'))
            )];
        if (\App\Filament\Support\CustomerAdminDetails::canView()) {
            $info = \App\Filament\Support\CustomerAdminDetails::kyc($this->record);
            $fields[] = Placeholder::make('kyc_source')->label('Verification Method')
                ->content($row === null && $info['photos'] !== []
                    ? 'Booking documents (Aadhaar + Driving Licence photos)'
                    : ($row?->method === 'manual' ? 'Manual review' : $info['source']));
            if ($row === null) {
                $links = collect($info['photos'])
                    ->map(fn ($u, $label) => '<a class="underline" target="_blank" rel="noopener" href="'.e($u).'">'.e($label).'</a>')
                    ->implode('<br>');
                if ($links !== '') {
                    $fields[] = Placeholder::make('kyc_trip_docs')->label('Uploaded documents')->content(new HtmlString($links));
                }
                $last4 = substr(preg_replace('/\D/', '', (string) $this->record->aadhar_number), -4);
                if (strlen($last4) === 4) {
                    $fields[] = Placeholder::make('kyc_trip_aadhaar')->label('Aadhaar Number')->content('XXXX XXXX '.$last4);
                }
                $dl = trim((string) $this->record->driving_licence_number);
                if ($dl !== '') {
                    $fields[] = Placeholder::make('kyc_trip_dl')->label('Driving Licence Number')->content('•••• '.substr($dl, -4));
                }
            }
        }
        if ($row?->method === 'digilocker' && !empty($row->evidence['aadhaar_verified'])) {
            $evidence = $row->evidence;

            foreach ([
                'aadhaar_name' => 'Aadhaar Name',
                'aadhaar_dob' => 'Date of Birth',
                'address' => 'Aadhaar Address',
                'gender' => 'Gender',
            ] as $key => $label) {
                $fields[] = Placeholder::make('digital_'.$key)
                    ->label($label)
                    ->content((string) ($evidence[$key] ?? 'Not available'));
            }

            $last4 = $evidence['aadhaar_last4'] ?? null;
            $fields[] = Placeholder::make('digital_masked_aadhaar')
                ->label('Masked Aadhaar')
                ->content(is_string($last4) && preg_match('/^[0-9]{4}$/', $last4)
                    ? 'XXXX XXXX '.$last4 : 'Not available');

            $fields[] = Placeholder::make('digital_aadhaar_status')
                ->label('Aadhaar Verification')
                ->content(new HtmlString('<span style="color:#15803d;font-weight:700;">&#10004; Verified via DigiLocker</span>'));

            if (!empty($evidence['photo']['base64'])) {
                $photoUrl = route('admin.customer-kyc.file', [
                    'user' => $this->record->id,
                    'slot' => 'digital_photo',
                ], false);

                $fields[] = Placeholder::make('digital_aadhaar_photo')
                    ->label('Verified Aadhaar Photo')
                    ->content(new HtmlString(
                        '<img src="'.e($photoUrl).'" alt="Aadhaar Photo" style="width:125px;height:145px;object-fit:cover;border-radius:10px;border:2px solid #16a34a;">'
                    ));
            }

            $fields[] = Placeholder::make('digital_dl_status')
                ->label('Driving Licence Verification')
                ->content(!empty($evidence['driving_licence_verified']) ? 'Verified' : 'Pending');
        }
        if ($row?->method === 'manual') {
            foreach (['masked_aadhaar' => 'Masked Aadhaar', 'licence_front' => 'Driving Licence front', 'licence_back' => 'Driving Licence back'] as $slot => $label) {
                $fields[] = Placeholder::make('evidence_'.$slot)->label($label)
                    ->content(new HtmlString('<a class="underline" target="_blank" rel="noopener" href="'.
                        e(route('admin.customer-kyc.file', ['user' => $this->record->id, 'slot' => $slot], false)).
                        '">Open private document</a>'));
            }
        }
        $fields[] = Select::make('action')->label('Decision')->options(($pending
            ? ['approve' => 'Approve manual KYC', 'reject' => 'Reject manual KYC'] : [])
            + ['reset' => 'Clear KYC and allow a fresh submission'])->required()->live();
        $fields[] = Checkbox::make('verified_documents')
            ->label('I verified the masked Aadhaar using its UIDAI secure QR, and checked the active car licence belongs to the same person.')
            ->visible(fn (Get $get): bool => $get('action') === 'approve');
        $fields[] = Textarea::make('reason')->maxLength(255)->visible(fn (Get $get): bool =>
            in_array($get('action'), ['reject', 'reset'], true))->required(fn (Get $get): bool =>
            in_array($get('action'), ['reject', 'reset'], true));
        return $fields;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'User Updated';
    }

    protected function afterSave(): void
    {
        // Check if is_active was changed from inactive to active
        if ($this->record->wasChanged('is_active') && $this->record->is_active) {
            // Check if user is a vendor/transporter (role 2)
            $user = $this->record;
            $user->load('roles');
            
            $isVendor = $user->roles->contains('id', 2) || $user->hasRole('Transporter');
            
            // Send WhatsApp message if user is a vendor and has mobile number
            if ($isVendor && $user->mobile && $user->email) {
                // Get password - if it's not changed, we can't send it
                // For security, we'll send a message without password or use a default message
                $message = "*Dear Vendor,*\n\n";
                $message .= "We are happy to inform you that your *vendor registration request has been approved.* 🎉\n\n";
                $message .= "Kindly find your login details below:\n\n";
                $message .= "🆔 *User ID:* " . $user->email . "\n\n";
                $message .= "🔑 *Password:* Please contact admin to get your password or use 'Forgot Password' feature.\n\n";
                $message .= "👉 *Click and Login:* www.duracabs.com/admin\n\n";
                $message .= "Thank you for joining *Dura Cabs Vendor Network!* 🚖\n\n";
                $message .= "For any assistance, please contact us at *+91 70888 73331*.";
                
                try {
                    WhatsAppService::send($user->mobile, $message);
                } catch (\Exception $e) {
                    \Log::error('WhatsApp vendor activation notification failed: ' . $e->getMessage());
                }
            }
        }
    }
}
