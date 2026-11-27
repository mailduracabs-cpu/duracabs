<?php

namespace App\Services;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;

final class SelfDriveVoiceCall
{
    public static function configured(): bool
    {
        $disk = self::disk();
        return str_starts_with((string) config('self_drive_voice.url'), 'wss://')
            && filled(config('self_drive_voice.key')) && filled(config('self_drive_voice.secret'))
            && ($disk['driver'] ?? null) === 's3'
            && filled($disk['bucket'] ?? null) && filled($disk['region'] ?? null)
            && filled($disk['key'] ?? null) && filled($disk['secret'] ?? null)
            && class_exists(\League\Flysystem\AwsS3V3\AwsS3V3Adapter::class);
    }

    private static function disk(): array
    {
        return (array) config('filesystems.disks.' . config('self_drive_voice.disk'));
    }

    public static function recordingPath(string $room): string
    {
        return 'self-drive-call-recordings/' . $room . '.mp4';
    }

    public function open(string $room): void
    {
        $disk = self::disk();
        $this->roomService('CreateRoom', [
            'name' => $room, 'max_participants' => 2,
            'empty_timeout' => 90, 'departure_timeout' => 15,
            'egress' => ['room' => [
                'audio_only' => true,
                'file_outputs' => [[
                    'file_type' => 'MP4',
                    'filepath' => self::recordingPath($room),
                    's3' => array_filter([
                        'access_key' => $disk['key'], 'secret' => $disk['secret'],
                        'bucket' => $disk['bucket'], 'region' => $disk['region'],
                        'endpoint' => $disk['endpoint'] ?? null,
                        'force_path_style' => $disk['use_path_style_endpoint'] ?? null,
                    ]),
                ]],
            ]],
        ]);
    }

    public function close(string $room): void
    {
        $this->roomService('DeleteRoom', ['room' => $room]);
    }

    public function connection(string $room, bool $customer): array
    {
        return [
            'url' => config('self_drive_voice.url'),
            'token' => $this->token($customer ? 'customer' : 'host', [
                'room' => $room, 'roomJoin' => true, 'canSubscribe' => true,
                'canPublish' => true, 'canPublishData' => false,
                'canPublishSources' => ['microphone'],
            ], 60),
        ];
    }

    private function roomService(string $method, array $data): void
    {
        $url = 'https://' . substr(rtrim((string) config('self_drive_voice.url'), '/'), 6);
        // Avoid surfacing provider responses or configuration in app error messages.
        $response = Http::connectTimeout(4)->timeout(8)
            ->withToken($this->token('duracabs-voice', ['roomCreate' => true], 30))
            ->post($url . '/twirp/livekit.RoomService/' . $method, $data);
        if (! $response->successful()) {
            throw new \RuntimeException('Voice service request failed.');
        }
    }

    private function token(string $identity, array $permissions, int $seconds): string
    {
        return JWT::encode([
            'iss' => config('self_drive_voice.key'), 'sub' => $identity,
            'nbf' => time() - 5, 'exp' => time() + $seconds, 'video' => $permissions,
        ], config('self_drive_voice.secret'), 'HS256');
    }
}
