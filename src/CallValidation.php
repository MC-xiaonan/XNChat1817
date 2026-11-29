<?php

namespace XN\Chat;

final class CallValidation
{
    public static function fields(array $body, array $allowed): void
    {
        if (array_diff(array_keys($body), $allowed)) Validation::fail('Unknown call field.');
    }

    public static function signal(string $kind, array $payload): string
    {
        if ($kind === 'offer' || $kind === 'answer') {
            self::fields($payload, ['type', 'sdp']);
            if (($payload['type'] ?? null) !== $kind || !is_string($payload['sdp'] ?? null) || $payload['sdp'] === '' || strlen($payload['sdp']) > 65536 || !preg_match('//u', $payload['sdp'])) Validation::fail('Invalid SDP payload.');
            $payload = ['type' => $kind, 'sdp' => $payload['sdp']];
        } elseif ($kind === 'ice') {
            self::fields($payload, ['candidates']);
            $candidates = $payload['candidates'] ?? null;
            if (!is_array($candidates) || !array_is_list($candidates) || count($candidates) < 1 || count($candidates) > 32) Validation::fail('Expected 1 to 32 ICE candidates.');
            foreach ($candidates as $c) {
                if (!is_array($c) || array_is_list($c)) Validation::fail('Invalid ICE candidate.');
                self::fields($c, ['candidate', 'sdpMid', 'sdpMLineIndex', 'usernameFragment']);
                if (!is_string($c['candidate'] ?? null) || strlen($c['candidate']) > 2048 || !preg_match('//u', $c['candidate'])) Validation::fail('Invalid ICE candidate.');
                if (!array_key_exists('sdpMid', $c) || ($c['sdpMid'] !== null && (!is_string($c['sdpMid']) || strlen($c['sdpMid']) > 256 || !preg_match('//u', $c['sdpMid'])))) Validation::fail('Invalid ICE mid.');
                if (!array_key_exists('sdpMLineIndex', $c) || ($c['sdpMLineIndex'] !== null && (!is_int($c['sdpMLineIndex']) || $c['sdpMLineIndex'] < 0 || $c['sdpMLineIndex'] > 65535))) Validation::fail('Invalid ICE line index.');
                if (array_key_exists('usernameFragment', $c) && $c['usernameFragment'] !== null && (!is_string($c['usernameFragment']) || strlen($c['usernameFragment']) > 256 || !preg_match('//u', $c['usernameFragment']))) Validation::fail('Invalid ICE username fragment.');
                if (strlen(json_encode($c, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > 2048) Validation::fail('ICE candidate exceeds 2 KiB.');
            }
        } else Validation::fail('Invalid signal kind.');
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($kind === 'ice' && strlen($encoded) > 16384) Validation::fail('ICE batch exceeds 16 KiB.');
        return $encoded;
    }
}
