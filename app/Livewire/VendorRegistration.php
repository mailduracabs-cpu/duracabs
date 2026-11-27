<?php

namespace App\Livewire;

use App\Models\Address;
use App\Models\FleetManagement\TransporterProfile;
use App\Models\Inquirys;
use App\Models\User;
use App\Services\OtpService;
use Illuminate\Support\Facades\Hash;
use Livewire\Component;

class VendorRegistration extends Component
{
    public string $step = 'mobile';
    public string $mode = 'register';

    public $partnerType = 'vendor';
    public $mobile;
    public $otp;


    public $name;
    public $email;
    public $password;
    public $companyName;
    public $city;
    public $state;
    public $address;

    public function sendOtp(OtpService $service)
    {
        session()->forget([
            'partner_registration_otp',
            'partner_registration_challenge',
            'partner_registration_verified',
        ]);

        $this->validate([
            'partnerType' => 'required|in:host,vendor',
            'mobile' => 'required|digits:10',
        ]);

        if (User::where('mobile', $this->mobile)->exists()) {
            $this->addError('mobile', 'Mobile already registered.');
            return;
        }

        $result = $service->sendPurposeOtp(
            (string) $this->mobile,
            'partner_web_registration',
            ['partner_type' => $this->partnerType]
        );

        if (!($result['status'] ?? false)) {
            $this->addError('mobile', $result['message'] ?? 'Unable to send OTP.');
            return;
        }

        session(['partner_registration_challenge' => [
            'mobile' => (string) $this->mobile,
            'type' => $this->partnerType,
            'id' => $result['verification_id'],
        ]]);

        $this->otp = '';
        $this->step = 'otp';
    }

    public function verifyOtp(OtpService $service)
    {
        $this->validate(['otp' => 'required|digits:4']);

        $challenge = session('partner_registration_challenge');

        if (!$challenge ||
            empty($challenge['id']) ||
            $challenge['mobile'] !== (string) $this->mobile ||
            $challenge['type'] !== $this->partnerType) {
            $this->addError('otp', 'Please request a new OTP.');
            return;
        }

        $result = $service->verifyPurposeOtp(
            (string) $this->mobile,
            'partner_web_registration',
            (string) $this->otp,
            $challenge['id']
        );

        if (!($result['status'] ?? false) ||
            ($result['data']['payload']['partner_type'] ?? null) !== $this->partnerType) {
            $this->addError('otp', $result['message'] ?? 'Invalid OTP.');
            return;
        }

        session()->forget('partner_registration_challenge');

        session(['partner_registration_verified' => [
            'mobile' => (string) $this->mobile,
            'type' => $this->partnerType,
            'expires' => now()->addMinutes(15)->timestamp,
        ]]);

        $this->otp = '';
        $this->step = 'profile';
    }

    public function save()
    {
        $verified = session('partner_registration_verified');

        if (!$verified ||
            ($verified['expires'] ?? 0) <= now()->timestamp ||
            $verified['mobile'] !== (string) $this->mobile ||
            $verified['type'] !== $this->partnerType) {
            $this->step = 'mobile';
            $this->addError('mobile', 'Please verify your mobile number first.');
            return;
        }

        $this->validate([
            'partnerType' => 'required|in:host,vendor',
            'name' => 'required|max:255',
            'companyName' => 'required|max:255',
            'email' => 'required|email|unique:users,email|max:255',
            'password' => 'required|min:6|max:255',
            'city' => 'required|max:255',
            'state' => 'required|max:255',
            'address' => 'required|max:255',
        ]);

        if (User::where('mobile', $this->mobile)->exists()) {
            $this->addError('mobile', 'This mobile number is already registered. Please login.');
            return;
        }

        $user = \Illuminate\Support\Facades\DB::transaction(function () {
            $user = User::create([
                    'name' => $this->name,
                    'email' => $this->email,
                    'mobile' => $this->mobile,
                    'company_name' => $this->companyName,
                    'password' => Hash::make($this->password),
                    'is_active' => true,
                ]);

                $user->assignRole(User::ROLE_TRANSPORTER);

                TransporterProfile::create([
                    'user_id' => $user->id,
                    'partner_type' => $this->partnerType,
                    'company_name' => $this->companyName,
                    'contact_person' => $this->name,
                    'mobile' => $this->mobile,
                    'email' => $this->email,
                    'office_address' => $this->address,
                    'city' => $this->city,
                    'state' => $this->state,
                    'status' => true,
                    'verification_status' => 'pending',
                ]);

                Inquirys::create([
                    'mobile' => $this->mobile,
                    'service' => 'none',
                    'type' => 'vendor',
                    'message' => 'Partner Type: ' . $this->partnerType . ' | Company: ' . $this->companyName . ' | Name: ' . $this->name,
                ]);

                address::create([
                    'full_name' => $this->name,
                    'phone' => $this->mobile,
                    'state' => $this->state,
                    'city' => $this->city,
                    'pickup_address' => $this->address,
                    'user_id' => $user->id,
                ]);

            return $user;
        });

        auth()->guard('customer')->logout();
        auth()->guard('web')->logout();
        auth()->guard('vendor')->login($user);
        session()->regenerate();

        session()->forget(['partner_registration_otp', 'partner_registration_verified', 'partner_registration_challenge']);

        return redirect('/partner/dashboard');
    }

    public function render()
    {
        return view('livewire.vendor-registration');
    }
}