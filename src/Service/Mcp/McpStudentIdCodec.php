<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Deterministic, tamper-proof opaque identifier codec for student_id in MCP grade tools.
 * Prevents sequential enumeration of internal user IDs while staying stateless.
 */
final class McpStudentIdCodec
{
    private const PREFIX = 'stu_';
    private const MAGIC = 'STU1';
    private const CIPHER = 'aes-256-ecb';

    private readonly string $key;

    public function __construct(
        #[Autowire('%kernel.secret%')]
        string $appSecret,
    ) {
        $this->key = hash('sha256', 'academie_mcp_student_id_v1:' . $appSecret, true);
    }

    public function encode(int $userId): string
    {
        if ($userId <= 0) {
            throw new \InvalidArgumentException('Student user ID must be positive.');
        }

        $tag = substr(hash_hmac('sha256', 'u:' . $userId, $this->key, true), 0, 4);
        $plain = pack('a4N', self::MAGIC, $userId) . $tag . "\x00\x00\x00\x00";
        $cipher = openssl_encrypt($plain, self::CIPHER, $this->key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        if (!is_string($cipher)) {
            throw new \RuntimeException('Unable to encode opaque student identifier.');
        }

        return self::PREFIX . rtrim(strtr(base64_encode($cipher), '+/', '-_'), '=');
    }

    public function decode(string $studentId): ?int
    {
        $trimmed = trim($studentId);
        if (!str_starts_with($trimmed, self::PREFIX)) {
            return null;
        }

        $encoded = substr($trimmed, strlen(self::PREFIX));
        if ($encoded === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $encoded)) {
            return null;
        }

        $padded = strtr($encoded, '-_', '+/');
        $mod = strlen($padded) % 4;
        if ($mod !== 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }

        $cipher = base64_decode($padded, true);
        if (!is_string($cipher) || strlen($cipher) !== 16) {
            return null;
        }

        $plain = openssl_decrypt($cipher, self::CIPHER, $this->key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        if (!is_string($plain) || strlen($plain) !== 16) {
            return null;
        }

        $unpacked = unpack('a4magic/Nid', substr($plain, 0, 8));
        if (!is_array($unpacked) || ($unpacked['magic'] ?? '') !== self::MAGIC) {
            return null;
        }

        $userId = (int) ($unpacked['id'] ?? 0);
        if ($userId <= 0) {
            return null;
        }

        $tag = substr($plain, 8, 4);
        $expectedTag = substr(hash_hmac('sha256', 'u:' . $userId, $this->key, true), 0, 4);
        if (!hash_equals($expectedTag, $tag)) {
            return null;
        }

        return $userId;
    }
}
