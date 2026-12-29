<?php

namespace App\Services\Messaging;

use App\Models\Mailbox;
use Closure;

/**
 * Kontrola DNS záznamov domény schránky (SPF, DMARC, bežné DKIM selektory).
 */
class MailboxDnsChecker
{
    /** @var list<string> */
    private const DKIM_SELECTORS = ['default', 'google', 'mail', 'dkim', 's1', 's2', 'websupport'];

    /** @var Closure(string): array<int, array<string, mixed>> */
    private Closure $resolver;

    /** @param (Closure(string): array<int, array<string, mixed>>)|null $resolver */
    public function __construct(?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? fn (string $host): array => @dns_get_record($host, DNS_TXT) ?: [];
    }

    /** @return array{domain: string, spf: array{status: string, record: ?string}, dmarc: array{status: string, record: ?string, policy: ?string}, dkim: array{status: string, selector: ?string, record: ?string}} */
    public function check(Mailbox $mailbox): array
    {
        $domain = $mailbox->domain();

        return [
            'domain' => $domain,
            'spf' => $this->checkSpf($domain),
            'dmarc' => $this->checkDmarc($domain),
            'dkim' => $this->checkDkim($domain),
        ];
    }

    /** @return array{status: string, record: ?string} */
    private function checkSpf(string $domain): array
    {
        $record = $this->findTxt($domain, '/^v=spf1\b/i');

        return [
            'status' => $record !== null ? 'ok' : 'missing',
            'record' => $record,
        ];
    }

    /** @return array{status: string, record: ?string, policy: ?string} */
    private function checkDmarc(string $domain): array
    {
        $record = $this->findTxt("_dmarc.{$domain}", '/^v=DMARC1\b/i');
        $policy = null;

        if ($record !== null && preg_match('/\bp=(none|quarantine|reject)\b/i', $record, $m)) {
            $policy = strtolower($m[1]);
        }

        return [
            'status' => $record !== null ? 'ok' : 'missing',
            'record' => $record,
            'policy' => $policy,
        ];
    }

    /** @return array{status: string, selector: ?string, record: ?string} */
    private function checkDkim(string $domain): array
    {
        foreach (self::DKIM_SELECTORS as $selector) {
            $record = $this->findTxt("{$selector}._domainkey.{$domain}", '/\bv=DKIM1\b/i');

            if ($record !== null) {
                return [
                    'status' => 'ok',
                    'selector' => $selector,
                    'record' => $record,
                ];
            }
        }

        return [
            'status' => 'unknown',
            'selector' => null,
            'record' => null,
        ];
    }

    private function findTxt(string $host, string $pattern): ?string
    {
        foreach (($this->resolver)($host) as $entry) {
            $txt = is_string($entry['txt'] ?? null)
                ? $entry['txt']
                : (is_array($entry['entries'] ?? null) ? implode('', $entry['entries']) : '');

            if ($txt !== '' && preg_match($pattern, trim($txt)) === 1) {
                return trim($txt);
            }
        }

        return null;
    }
}
