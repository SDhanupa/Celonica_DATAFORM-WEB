<?php

namespace App\Services\Ndi;

use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Encryption at rest for NDI evidence files (Database Architecture: security). Files are encrypted with AES-256-GCM
 * under NDI_DATA_KEY before they reach the disk, so a copied volume or backup of storage/ reveals nothing.
 *
 * Key custody: NDI_DATA_KEY is a server secret held by the deployment owner, separate from APP_KEY so either can be
 * rotated alone. Rotation: move the old key into NDI_DATA_PREVIOUS_KEYS (comma-separated), set a new NDI_DATA_KEY,
 * run `php artisan ndi:encrypt-evidence`. Losing every key that encrypted a file makes that file unreadable.
 */
class EvidenceVault
{
    public const SCHEME = 'aes-256-gcm-v1';
    private const DISK = 'local';

    /** @return array{0:Encrypter, 1:string} current encrypter and its key id */
    public static function current(): array
    {
        $key = self::decode(config('services.ndi_data.key'));
        if ($key === null) throw new RuntimeException('NDI_DATA_KEY is not set, so evidence cannot be stored encrypted. Generate one with `php artisan ndi:data-key`.');
        return [new Encrypter($key, 'aes-256-gcm'), self::keyId($key)];
    }

    public static function configured(): bool
    {
        return self::decode(config('services.ndi_data.key')) !== null;
    }

    /** Encrypts $contents and writes it to $path. Returns the key id to store with the record. */
    public static function put(string $path, string $contents): string
    {
        [$enc, $id] = self::current();
        Storage::disk(self::DISK)->put($path, $enc->encryptString($contents));
        return $id;
    }

    /** The plaintext of a stored evidence file; plaintext files from before encryption are returned as they are. */
    public static function get(string $path, ?string $scheme, ?string $keyId): string
    {
        $raw = Storage::disk(self::DISK)->get($path);
        if ($raw === null) throw new RuntimeException('The file is missing from storage.');
        if ($scheme === null) return $raw;
        if ($scheme !== self::SCHEME) throw new RuntimeException("Unknown evidence encryption scheme $scheme.");
        $key = self::keys()[$keyId] ?? null;
        if ($key === null) throw new RuntimeException("The key that encrypted this file ($keyId) is not configured. Add it to NDI_DATA_PREVIOUS_KEYS.");
        return (new Encrypter($key, 'aes-256-gcm'))->decryptString($raw);
    }

    /** key id => raw key, current key first. */
    public static function keys(): array
    {
        $keys = [];
        foreach (array_merge([config('services.ndi_data.key')], explode(',', (string) config('services.ndi_data.previous_keys'))) as $encoded) {
            $key = self::decode(trim((string) $encoded));
            if ($key !== null) $keys[self::keyId($key)] ??= $key;
        }
        return $keys;
    }

    public static function keyId(string $rawKey): string
    {
        return substr(hash('sha256', 'ndi-evidence-key:' . $rawKey), 0, 16);
    }

    public static function generate(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    private static function decode(?string $value): ?string
    {
        if (!$value) return null;
        $raw = str_starts_with($value, 'base64:') ? base64_decode(substr($value, 7), true) : null;
        if ($raw === false || $raw === null || strlen($raw) !== 32) throw new RuntimeException('An NDI data key must be "base64:" followed by 32 random bytes.');
        return $raw;
    }
}
