<?php

declare(strict_types=1);

namespace App\Service;

/** Bounded RFC 1035 messages for the address and alias types used to fetch websites. */
final class VerificationDnsMessage
{
    public const MAX_BYTES = 65535;

    public static function wireType(int $type): int
    {
        return match ($type) {
            DNS_A => 1, DNS_CNAME => 5, DNS_AAAA => 28,
            default => throw new \InvalidArgumentException('Unsupported verification DNS record type.'),
        };
    }

    /** Only public ASCII DNS names may leave the application through DoH. */
    public static function publicName(string $name): string
    {
        $name = strtolower(str_ends_with($name, '.') ? substr($name, 0, -1) : $name);
        if ($name === '' || strlen($name) > 253 || !str_contains($name, '.')
            || !preg_match('/\A[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?(?:\.[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?)+\z/D', $name)
            || preg_match('/\.(?:localhost|local|internal|test|invalid|example|onion|lan|home)\z/D', $name)
            || str_ends_with($name, '.home.arpa') || preg_match('/\.[0-9]+\z/D', $name)) {
            throw new \InvalidArgumentException('Use a public DNS name for verification.');
        }
        return $name;
    }

    public static function question(string $host, int $type): string
    {
        $name = '';
        foreach (explode('.', self::publicName($host)) as $label) $name .= chr(strlen($label)).$label;
        // RFC 8484 recommends ID zero. RD is set; CD is not set. No ECS option.
        return pack('nnnnnn', 0, 0x0100, 1, 0, 0, 0).$name."\0".pack('nn', self::wireType($type), 1);
    }

    /** @return list<array<string,mixed>> Native dns_get_record-compatible records. */
    public static function records(string $message, string $host, int $type): array
    {
        $host = self::publicName($host);
        $wanted = self::wireType($type);
        $length = strlen($message);
        if ($length < 12 || $length > self::MAX_BYTES) self::invalid();
        $header = unpack('nid/nflags/nquestions/nanswers/nauthority/nadditional', substr($message, 0, 12));
        if ($header['id'] !== 0 || $header['questions'] !== 1
            || ($header['flags'] & 0x8000) === 0 || ($header['flags'] & 0x7800) !== 0
            || ($header['flags'] & 0x0200) !== 0 || ($header['flags'] & 0x0050) !== 0) self::invalid();
        $total = $header['answers'] + $header['authority'] + $header['additional'];
        if ($header['answers'] > 128 || $total > 256) throw new VerificationNetworkException('dns', 'response_too_large');
        $offset = 12;
        if (self::name($message, $offset) !== $host || $offset + 4 > $length) self::invalid();
        $question = unpack('ntype/nclass', substr($message, $offset, 4));
        $offset += 4;
        if ($question['type'] !== $wanted || $question['class'] !== 1) self::invalid();
        $rcode = $header['flags'] & 0x000f;
        if (!in_array($rcode, [0, 3], true)) throw new VerificationNetworkException('dns', 'https_rejected');
        $records = [];
        for ($index = 0; $index < $total; ++$index) {
            $owner = self::name($message, $offset);
            if ($offset + 10 > $length) self::invalid();
            $record = unpack('ntype/nclass/Nttl/nlength', substr($message, $offset, 10));
            $offset += 10;
            $end = $offset + $record['length'];
            if ($end > $length) self::invalid();
            // An EDNS extended error must not look like a successful low RCODE.
            if ($record['type'] === 41 && ($record['ttl'] & 0xff000000) !== 0) throw new VerificationNetworkException('dns', 'https_rejected');
            if ($index < $header['answers'] && $owner === $host && $record['class'] === 1
                && in_array($record['type'], [$wanted, 5], true)) {
                $row = ['host' => $owner, 'class' => 'IN', 'ttl' => $record['ttl']];
                switch ($record['type']) {
                    case 1:
                    case 28:
                        if ($record['length'] !== ($record['type'] === 1 ? 4 : 16)) self::invalid();
                        $row['type'] = $record['type'] === 1 ? 'A' : 'AAAA';
                        $row[$record['type'] === 1 ? 'ip' : 'ipv6'] = inet_ntop(substr($message, $offset, $record['length']));
                        break;
                    case 5:
                        $position = $offset;
                        $row['type'] = 'CNAME';
                        $row['target'] = self::name($message, $position);
                        if ($position !== $end || $row['target'] === '') self::invalid();
                        break;
                    default: self::invalid();
                }
                $records[] = $row;
            }
            $offset = $end;
        }
        if ($offset !== $length) self::invalid();
        // NXDOMAIN is an authoritative negative outcome, not a transport retry.
        return $rcode === 3 ? [] : $records;
    }

    /** Decode a bounded compressed name; pointers must refer backwards. */
    private static function name(string $message, int &$offset): string
    {
        $cursor = $offset;
        $jumped = false;
        $labels = [];
        $visited = [];
        $size = 0;
        for ($steps = 0; $steps < 128; ++$steps) {
            if ($cursor >= strlen($message) || isset($visited[$cursor])) self::invalid();
            $visited[$cursor] = true;
            $length = ord($message[$cursor]);
            if (($length & 0xc0) === 0xc0) {
                if ($cursor + 1 >= strlen($message)) self::invalid();
                $pointer = (($length & 0x3f) << 8) | ord($message[$cursor + 1]);
                if ($pointer < 12 || $pointer >= $cursor) self::invalid();
                if (!$jumped) $offset = $cursor + 2;
                $jumped = true;
                $cursor = $pointer;
                continue;
            }
            if (($length & 0xc0) !== 0) self::invalid();
            ++$cursor;
            if ($length === 0) {
                if (!$jumped) $offset = $cursor;
                return strtolower(implode('.', $labels));
            }
            if ($cursor + $length > strlen($message)) self::invalid();
            $label = substr($message, $cursor, $length);
            // These are host/service labels, not arbitrary binary DNS names.
            if (!preg_match('/\A[a-z0-9_*-]+\z/Di', $label)) self::invalid();
            $size += $length + ($labels === [] ? 0 : 1);
            if ($size > 253) self::invalid();
            $labels[] = $label;
            $cursor += $length;
        }
        self::invalid();
    }

    private static function invalid(): never
    {
        throw new VerificationNetworkException('dns', 'https_invalid_response');
    }
}
