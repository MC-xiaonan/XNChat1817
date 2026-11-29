<?php

namespace XN\Chat;

use XN\Chat\Api\ApiError;

final class Validation
{
    public static function fail(string $message): never { throw new ApiError(422, 'invalid_request', $message); }

    public static function uuid(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $value)) {
            self::fail('Expected a UUID.');
        }
        return strtolower($value);
    }

    public static function conversationId(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,18}$/D', $value)) self::fail('Invalid conversation identifier.');
        return $value;
    }

    public static function attachmentIds(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 2) self::fail('Invalid attachment list.');
        $ids = array_map(fn ($id) => self::uuid($id), $value);
        if (count(array_unique($ids)) !== count($ids)) self::fail('Duplicate attachment identifier.');
        sort($ids, SORT_STRING);
        return $ids;
    }

    public static function text(mixed $value, int $max, bool $empty = false): string
    {
        if (!is_string($value) || strlen($value) > $max || !preg_match('//u', $value) || (!$empty && trim($value) === '') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $value)) {
            self::fail('Invalid text field.');
        }
        return trim($value);
    }

    public static function ids(mixed $ids, int $max = 100): array
    {
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > $max) self::fail('Invalid identifier list.');
        $out = [];
        foreach ($ids as $id) {
            if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string) $id) || (int) $id > 4294967295) self::fail('Invalid user identifier.');
            $out[] = (int) $id;
        }
        return array_values(array_unique($out));
    }

    public static function base64(mixed $value, int $min, int $max): string
    {
        if (!is_string($value) || strlen($value) > (int) ceil($max / 3) * 4) self::fail('Invalid envelope encoding or size.');
        $decoded = base64_decode($value, true);
        if ($decoded === false || base64_encode($decoded) !== $value || strlen($decoded) < $min || strlen($decoded) > $max) self::fail('Invalid envelope encoding or size.');
        return $decoded;
    }

    public static function publicKey(mixed $key): array
    {
        if (!is_array($key) || ($key['kty'] ?? null) !== 'EC' || ($key['crv'] ?? null) !== 'P-256' || array_key_exists('d', $key)) self::fail('A public EC P-256 JWK is required.');
        $coords = [];
        foreach (['x', 'y'] as $name) {
            $value = $key[$name] ?? null;
            if (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $value)) self::fail('Invalid P-256 coordinate.');
            $raw = base64_decode(strtr($value, '-_', '+/').'=', true);
            if ($raw === false || strlen($raw) !== 32 || rtrim(strtr(base64_encode($raw), '+/', '-_'), '=') !== $value) self::fail('Invalid P-256 coordinate.');
            $coords[] = $raw;
        }
        // SubjectPublicKeyInfo: id-ecPublicKey + prime256v1, uncompressed point.
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d03010703420004').implode('', $coords);
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        $public = openssl_pkey_get_public($pem);
        $details = $public === false ? false : openssl_pkey_get_details($public);
        if (!$details || ($details['ec']['curve_name'] ?? '') !== 'prime256v1') self::fail('Invalid P-256 public point.');
        return ['kty' => 'EC', 'crv' => 'P-256', 'x' => $key['x'], 'y' => $key['y'], 'ext' => true];
    }
}
