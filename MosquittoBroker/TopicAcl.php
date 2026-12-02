<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker;

use Burki24\MosquittoBroker\Mqtt5\Packet;
use RuntimeException;

final class TopicAcl
{
    public const MAX_BYTES = 262144;
    public const INVALID_LINE = 'The ACL file contains an unsupported or invalid rule on line %d.';
    private const ACCESS = ['read', 'write', 'readwrite', 'deny'];
    private const INVALID_RULE = 'Check the users, topic filters and access types in the MQTT ACL.';

    public static function read(string $path): array
    {
        $absolute = PHP_OS_FAMILY === 'Windows' ? preg_match('~\A[A-Za-z]:[/\\\\]~', $path) === 1 : str_starts_with($path, '/');
        $file = $absolute && !str_contains($path, "\0") ? realpath($path) : false;
        $contents = $file !== false && is_file($file) ? @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1) : false;
        if ($contents === false || strlen($contents) > self::MAX_BYTES) {
            throw new RuntimeException('Enter the absolute path of a readable local ACL file up to 256 KiB.');
        }
        return self::snapshot($contents);
    }

    public static function snapshot(string $contents): array
    {
        $user = '';
        $rules = [];
        foreach (explode("\n", $contents) as $index => $line) {
            $line = trim($line, " \t\r");
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            [$kind, $value] = preg_split('/[ \t]+/', $line, 2) + [1 => ''];
            try {
                if ($kind === 'user') {
                    if ($value === '' || !self::validUser($value)) {
                        throw new RuntimeException(self::INVALID_RULE);
                    }
                    $user = $value;
                    continue;
                }
                [$first, $rest] = preg_split('/[ \t]+/', $value, 2) + [1 => ''];
                $topic = $rest === '' ? $first : $rest;
                $access = $rest === '' ? 'readwrite' : $first;
                $ruleUser = $kind === 'pattern' ? '' : $user;
                self::validateRow($ruleUser, $topic, $access, $kind);
                $rules[] = ['Kind' => $kind, 'User' => $ruleUser, 'Topic' => $topic, 'Access' => $access];
            } catch (RuntimeException) {
                throw new RuntimeException(self::INVALID_LINE, $index + 1);
            }
        }
        return ['rules' => $rules, 'sha256' => hash('sha256', $contents)];
    }

    public static function render(mixed $rules): string
    {
        if (!is_array($rules) || !array_is_list($rules)) {
            throw new RuntimeException(self::INVALID_RULE);
        }
        $users = ['' => []];
        $patterns = [];
        foreach ($rules as $rule) {
            $kind = $rule['Kind'] ?? 'topic';
            $user = $rule['User'] ?? null;
            $topic = $rule['Topic'] ?? null;
            $access = $rule['Access'] ?? null;
            self::validateRow($user, $topic, $access, $kind);
            if ($kind === 'pattern') {
                $patterns[] = "pattern $access $topic\n";
            } else {
                $users[$user][] = "topic $access $topic\n";
            }
        }
        $contents = "# MQTT topic permissions\n" . implode('', $patterns);
        foreach ($users as $user => $entries) {
            $contents .= ($user === '' ? '' : "user $user\n") . implode('', $entries);
        }
        return $contents;
    }

    private static function validateRow(mixed $user, mixed $topic, mixed $access, mixed $kind): void
    {
        if (!is_string($user) || !self::validUser($user)
            || !is_string($topic) || trim($topic) !== $topic || preg_match('/[\x00-\x1f\x7f]/', $topic) !== 0
            || !Packet::isTopic($topic, true) || !in_array($access, self::ACCESS, true)
            || !in_array($kind, ['topic', 'pattern'], true) || ($kind === 'pattern' && $user !== '')) {
            throw new RuntimeException(self::INVALID_RULE);
        }
    }

    private static function validUser(string $user): bool
    {
        return trim($user) === $user && strlen($user) <= 65535
            && preg_match('/[\x00-\x1f\x7f]/', $user) === 0 && mb_check_encoding($user, 'UTF-8');
    }
}
