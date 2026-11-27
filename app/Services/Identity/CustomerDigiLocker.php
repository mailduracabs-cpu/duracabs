<?php

namespace App\Services\Identity;

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class CustomerDigiLocker
{
    private const TYPES = ['aadhaar', 'driving_license'];

    public function __construct(private SandboxIdentityClient $sandbox) {}

    public function environment(): string
    {
        return $this->sandbox->environment();
    }

    public function start(): array
    {
        $returnUrl = (string) config('customer_kyc.return_url');
        if (!$this->allowedUrl($returnUrl, [strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST))])) {
            throw new IdentityProviderException('The customer verification return URL is not configured.');
        }
        $data = $this->sandbox->call('POST', '/kyc/digilocker/sessions/init', [
            '@entity' => 'in.co.sandbox.kyc.digilocker.session.request',
            'flow' => 'signin',
            'redirect_url' => $returnUrl,
            'doc_types' => self::TYPES,
            'options' => ['verification_method' => ['aadhaar'], 'pinless' => true],
        ]);
        if (!is_string($data['session_id'] ?? null) || strlen($data['session_id']) > 100
            || $data['session_id'] === '' || !$this->allowedUrl((string) ($data['authorization_url'] ?? ''),
                ['digilocker.meripehchaan.gov.in', 'digilocker.gov.in', 'www.digilocker.gov.in'])) {
            throw new IdentityProviderException('The verification provider returned an invalid session.', 502);
        }
        return $data;
    }

    public function check(string $reference): array
    {
        $provider = $this->sandbox->status($reference);
        if (($provider['id'] ?? null) !== $reference) {
            throw new IdentityProviderException('The provider session did not match.', 502);
        }
        $state = $provider['status'] ?? '';
        if ($state === 'created') return ['state' => 'pending_digital'];
        if (in_array($state, ['failed', 'expired'], true)) return ['state' => 'digital_incomplete'];
        if ($state !== 'succeeded') throw new IdentityProviderException('The verification result is unavailable.');
        $consented = $provider['documents_consented'] ?? null;
        if (!is_array($consented) || array_diff(self::TYPES, $consented)) {
            return ['state' => 'digital_incomplete'];
        }
        // Synthetic test results never approve a production customer.
        if ($this->environment() !== 'live') return ['state' => 'test_verified'];
        $aadhaar = $this->document($reference, 'aadhaar', ['in.gov.uidai']);
        $licence = $this->document($reference, 'driving_license', config('customer_kyc.licence_issuers', []));
        $evidence = $this->matchDocuments($aadhaar, $licence);
        return $evidence === null ? ['state' => 'digital_incomplete'] : ['state' => 'verified', 'evidence' => $evidence];
    }

    private function document(string $reference, string $type, array $issuers): string
    {
        $result = $this->sandbox->call('GET', '/kyc/digilocker/sessions/'.rawurlencode($reference).'/documents/'.$type);
        foreach (is_array($result['files'] ?? null) ? $result['files'] : [] as $file) {
            if (!is_array($file) || !in_array(strtolower((string) ($file['metadata']['issuer_id'] ?? '')), $issuers, true)
                || !in_array(strtolower((string) ($file['metadata']['ContentType'] ?? '')), ['application/xml', 'text/xml'], true)) continue;
            $url = (string) ($file['url'] ?? '');
            if (!$this->allowedUrl($url, config('sandbox_identity.document_hosts', []))) continue;
            try {
                $response = Http::connectTimeout(5)->timeout(12)
                    ->withOptions(['allow_redirects' => false, 'stream' => true])->get($url);
                if (!$response->successful()) break;
                $stream = $response->toPsrResponse()->getBody();
                try {
                    $xml = '';
                    while (!$stream->eof() && strlen($xml) <= 2 * 1024 * 1024) {
                        $part = $stream->read(8192);
                        if ($part === '') break;
                        $xml .= $part;
                    }
                } finally { $stream->close(); }
                return $xml;
            } catch (ConnectionException) {
                throw new IdentityProviderException('Verification is temporarily unavailable. Please retry.');
            }
        }
        throw new IdentityProviderException('An issued document could not be retrieved. You can submit for manual review.', 422);
    }

    public function matchDocuments(string $aadhaar, string $licence): ?array
    {
        $a = $this->xml($aadhaar);
        $d = $this->xml($licence);
        if (!$a || !$d) return null;
        $ax = new DOMXPath($a);
        $dx = new DOMXPath($d);
        $poi = $ax->query('//*[local-name()="UidData"]/*[local-name()="Poi"]');
        $cert = $d->documentElement;
        if ($poi->length !== 1 || !$cert || $cert->localName !== 'Certificate'
            || $cert->getAttribute('type') !== 'DRVLC' || $cert->getAttribute('status') !== 'A') return null;
        $person = $dx->query('./*[local-name()="IssuedTo"]/*[local-name()="Person"]', $cert);
        if ($person->length !== 1) return null;
        $categories = $dx->query('./*[local-name()="CertificateData"]/*[local-name()="DrivingLicense"]/*[local-name()="Categories"]/*[local-name()="Category"]', $cert);
        $car = false;
        foreach ($categories as $category) {
            $car = $car || in_array(strtoupper($category->getAttribute('abbreviation')), ['LMV', 'LMV-NT', 'LMVNT'], true);
        }
        $normal = static fn (string $s): string => mb_strtolower(preg_replace('/[^\pL\pN]+/u', '', $s) ?? '');
        $identity = $poi->item(0);
        $holder = $person->item(0);
        $dob = $this->date($identity->getAttribute('dob'));
        $expiry = $this->date($cert->getAttribute('expiryDate'));
        $number = preg_replace('/[^A-Z0-9]/', '', strtoupper($cert->getAttribute('number')));
        $name = $normal($identity->getAttribute('name'));
        if (!$car || $name === '' || $name !== $normal($holder->getAttribute('name'))
            || !$dob || $dob !== $this->date($holder->getAttribute('dob'))
            || !$expiry || $expiry < now('Asia/Kolkata')->toDateString() || strlen($number) < 5) return null;

        $uid = $identity->parentNode;
        $addressNode = $ax->query('./*[local-name()="Poa"]', $uid)->item(0);
        $address = [];
        if ($addressNode instanceof \DOMElement) {
            foreach (['house', 'street', 'lm', 'loc', 'vtc', 'subdist', 'dist', 'state', 'pc', 'po', 'country'] as $key) {
                $value = trim($addressNode->getAttribute($key));
                if ($value !== '') {
                    $address[] = $value;
                }
            }
        }
        $photoNode = $ax->query('./*[local-name()="Pht" or local-name()="Photo"]', $uid)->item(0);
        $photo = base64_decode(preg_replace('/\s+/', '', $photoNode?->textContent ?? ''), true);
        $image = is_string($photo) && $photo !== '' && strlen($photo) <= 512 * 1024
            ? @getimagesizefromstring($photo) : false;
        $mime = $image['mime'] ?? null;
        $aadhaarLast4 = preg_match('/([0-9]{4})$/', trim($uid->getAttribute('uid')), $match) ? $match[1] : null;

        return [
            'licence_last4' => substr($number, -4),
            'licence_expires_on' => $expiry,
            'licence_number' => $number,
            'aadhaar_last4' => $aadhaarLast4,
            'address' => implode(', ', array_unique($address)),
            'gender' => trim($identity->getAttribute('gender')),
            'photo' => in_array($mime, ['image/jpeg', 'image/png'], true)
                ? ['mime' => $mime, 'base64' => base64_encode($photo)] : null,
        ];
    }


    public function verifyAadhaar(string $reference): array
    {
        $provider = $this->sandbox->status($reference);
        if (($provider['id'] ?? null) !== $reference
            || ($provider['status'] ?? null) !== 'succeeded'
            || !in_array('aadhaar', $provider['documents_consented'] ?? [], true)) {
            return ['state' => 'digital_incomplete'];
        }

        if ($this->environment() !== 'live') {
            return ['state' => 'test_verified'];
        }

        $xml = $this->xml($this->document($reference, 'aadhaar', ['in.gov.uidai']));
        if (!$xml) return ['state' => 'digital_incomplete'];

        $xpath = new DOMXPath($xml);
        $nodes = $xpath->query('//*[local-name()="UidData"]');
        if ($nodes->length !== 1) return ['state' => 'digital_incomplete'];

        $uid = $nodes->item(0);
        $poi = $xpath->query('./*[local-name()="Poi"]', $uid)->item(0);
        if (!$poi instanceof \DOMElement) return ['state' => 'digital_incomplete'];

        $name = trim($poi->getAttribute('name'));
        $dob = $this->date($poi->getAttribute('dob'));
        $gender = strtoupper(trim($poi->getAttribute('gender')));
        if ($name === '' || !$dob || !in_array($gender, ['M', 'F', 'T', 'O'], true)) {
            return ['state' => 'digital_incomplete'];
        }

        $address = [];
        $poa = $xpath->query('./*[local-name()="Poa"]', $uid)->item(0);
        if ($poa instanceof \DOMElement) {
            foreach (['house', 'street', 'lm', 'loc', 'vtc', 'subdist', 'dist', 'state', 'pc', 'po', 'country'] as $key) {
                $value = trim($poa->getAttribute($key));
                if ($value !== '') $address[] = $value;
            }
        }

        $photoNode = $xpath->query('./*[local-name()="Pht" or local-name()="Photo"]', $uid)->item(0);
        $photo = base64_decode(preg_replace('/\\s+/', '', $photoNode?->textContent ?? ''), true);
        $image = is_string($photo) && $photo !== '' && strlen($photo) <= 512 * 1024
            ? @getimagesizefromstring($photo) : false;
        $mime = $image['mime'] ?? null;
        $last4 = preg_match('/([0-9]{4})$/', trim($uid->getAttribute('uid')), $match) ? $match[1] : null;

        return ['state' => 'verified', 'evidence' => [
            'aadhaar_verified' => true,
            'aadhaar_name' => $name,
            'aadhaar_dob' => $dob,
            'aadhaar_last4' => $last4,
            'address' => implode(', ', array_unique($address)),
            'gender' => $gender,
            'photo' => in_array($mime, ['image/jpeg', 'image/png'], true)
                ? ['mime' => $mime, 'base64' => base64_encode($photo)] : null,
            'driving_licence_verified' => false,
        ]];
    }

    private function date(string $value): ?string
    {
        foreach (['d-m-Y', 'Y-m-d', 'd/m/Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($date && $date->format($format) === $value) return $date->format('Y-m-d');
        }
        return null;
    }

    private function xml(string $value): ?DOMDocument
    {
        if ($value === '' || strlen($value) > 2 * 1024 * 1024 || preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $value)) return null;
        $doc = new DOMDocument();
        return @$doc->loadXML($value, LIBXML_NONET | LIBXML_NOBLANKS) ? $doc : null;
    }

    private function allowedUrl(string $url, array $hosts): bool
    {
        $parts = parse_url($url);
        return $parts && ($parts['scheme'] ?? null) === 'https' && isset($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass'])
            && ($parts['port'] ?? 443) === 443
            && in_array(strtolower($parts['host']), array_map('strtolower', $hosts), true);
    }
}
