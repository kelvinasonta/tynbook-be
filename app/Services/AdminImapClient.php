<?php

namespace App\Services;

use RuntimeException;

class AdminImapClient
{
    /** @var resource|null */
    private $socket = null;

    private int $tagCounter = 0;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $encryption,
        private readonly string $username,
        private readonly string $password,
        private readonly int $timeout = 12,
    ) {}

    public function __destruct()
    {
        $this->disconnect();
    }

    public function connect(): void
    {
        if ($this->socket !== null) {
            return;
        }

        $scheme = strtolower($this->encryption) === 'ssl' ? 'ssl://' : 'tcp://';
        $errno = 0;
        $errstr = '';

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
        ]);

        $socket = @stream_socket_client(
            "{$scheme}{$this->host}:{$this->port}",
            $errno,
            $errstr,
            $this->timeout,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if (! is_resource($socket)) {
            throw new RuntimeException("Unable to connect to IMAP server ({$errstr} [{$errno}]).");
        }

        stream_set_timeout($socket, $this->timeout);
        $this->socket = $socket;

        // Read greeting
        $greeting = $this->readLine();
        if (! str_starts_with($greeting, '* OK') && ! str_starts_with($greeting, '* PREAUTH')) {
            throw new RuntimeException("Unexpected IMAP greeting: {$greeting}");
        }

        if (strtolower($this->encryption) === 'tls') {
            $this->command('STARTTLS');
            $cryptoOk = @stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($cryptoOk !== true) {
                throw new RuntimeException('Failed to negotiate STARTTLS with IMAP server.');
            }
        }

        $userEsc = $this->quote($this->username);
        $passEsc = $this->quote($this->password);
        $this->command("LOGIN {$userEsc} {$passEsc}");
    }

    public function disconnect(): void
    {
        if (is_resource($this->socket)) {
            @fwrite($this->socket, "Z999 LOGOUT\r\n");
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    public function testConnection(): array
    {
        $this->connect();
        $folders = $this->listFolders();
        $this->disconnect();

        return [
            'ok' => true,
            'folders' => $folders,
        ];
    }

    /**
     * @return string[]
     */
    public function listFolders(): array
    {
        $this->connect();
        $lines = $this->command('LIST "" "*"');
        $folders = [];
        foreach ($lines as $line) {
            if (preg_match('/^\*\s+LIST\s+\([^)]*\)\s+(?:"[^"]*"|NIL)\s+(.+)$/i', trim($line), $m)) {
                $name = trim($m[1]);
                if (str_starts_with($name, '"') && str_ends_with($name, '"')) {
                    $name = stripcslashes(substr($name, 1, -1));
                }
                if ($name !== '') {
                    $folders[] = $name;
                }
            }
        }

        return $folders ?: ['INBOX'];
    }

    /**
     * @return array{messages: array<int, array<string, mixed>>, total: int}
     */
    public function fetchMessages(string $folder = 'INBOX', int $page = 1, int $limit = 25, string $search = ''): array
    {
        $this->connect();
        $this->command('SELECT '.$this->quote($folder));

        $criteria = 'ALL';
        if (trim($search) !== '') {
            $q = $this->quote(trim($search));
            $criteria = "OR SUBJECT {$q} FROM {$q}";
        }

        $searchLines = $this->command("UID SEARCH {$criteria}");
        $uids = [];
        foreach ($searchLines as $line) {
            if (preg_match('/^\*\s+SEARCH\s*(.*)$/i', trim($line), $m)) {
                $parts = preg_split('/\s+/', trim($m[1])) ?: [];
                foreach ($parts as $part) {
                    if (ctype_digit($part)) {
                        $uids[] = (int) $part;
                    }
                }
            }
        }

        rsort($uids);
        $total = count($uids);
        $offset = max(0, ($page - 1) * $limit);
        $slice = array_slice($uids, $offset, $limit);

        if ($slice === []) {
            return ['messages' => [], 'total' => $total];
        }

        $uidSet = implode(',', $slice);
        $fetchLines = $this->command(
            "UID FETCH {$uidSet} (UID FLAGS INTERNALDATE BODY.PEEK[HEADER.FIELDS (FROM TO SUBJECT DATE MESSAGE-ID)])"
        );

        $parsed = $this->parseFetchResponses($fetchLines);
        usort($parsed, fn (array $a, array $b): int => ($b['uid'] ?? 0) <=> ($a['uid'] ?? 0));

        return [
            'messages' => $parsed,
            'total' => $total,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchMessage(string $folder, int $uid): ?array
    {
        $this->connect();
        $this->command('SELECT '.$this->quote($folder));

        $uid = max(1, $uid);
        $fetchLines = $this->command("UID FETCH {$uid} (UID FLAGS INTERNALDATE BODY[])");
        $parsed = $this->parseFetchResponses($fetchLines, true);
        if ($parsed === []) {
            return null;
        }

        // Mark as seen
        try {
            $this->command("UID STORE {$uid} +FLAGS (\\Seen)");
        } catch (RuntimeException) {
            // Non-fatal if server rejects flag update
        }

        return $parsed[0];
    }

    public function deleteMessage(string $folder, int $uid): void
    {
        $uid = max(1, $uid);
        $this->connect();
        $this->command('SELECT '.$this->quote($folder));
        $this->command("UID STORE {$uid} +FLAGS (\\Deleted)");
        $this->command('EXPUNGE');
    }

    /**
     * @return string[]
     */
    private function command(string $cmd): array
    {
        if (! is_resource($this->socket)) {
            throw new RuntimeException('IMAP socket is not connected.');
        }

        if (preg_match('/[\r\n\0]/', $cmd) === 1) {
            throw new RuntimeException('Invalid IMAP command: control characters are not permitted.');
        }

        $tag = 'A'.str_pad((string) (++$this->tagCounter), 4, '0', STR_PAD_LEFT);
        fwrite($this->socket, "{$tag} {$cmd}\r\n");

        $lines = [];
        while (true) {
            $line = $this->readLine();
            if (preg_match("/^{$tag}\s+(OK|NO|BAD)\b(.*)$/i", $line, $m)) {
                $status = strtoupper($m[1]);
                $detail = trim($m[2]);
                if ($status !== 'OK') {
                    throw new RuntimeException("IMAP {$status}: {$detail}");
                }
                break;
            }
            $lines[] = $line;

            // Check if the line ends with an IMAP literal size {123}
            if (preg_match('/\{(\d+)\}\r?\n?$/', $line, $lit)) {
                $bytes = (int) $lit[1];
                if ($bytes > 0) {
                    $lines[] = $this->readExact($bytes);
                }
            }
        }

        return $lines;
    }

    private function readLine(): string
    {
        if (! is_resource($this->socket)) {
            throw new RuntimeException('IMAP socket closed.');
        }
        $line = fgets($this->socket);
        if ($line === false) {
            throw new RuntimeException('IMAP connection timed out or closed unexpectedly.');
        }

        return rtrim($line, "\r\n");
    }

    private function readExact(int $bytes): string
    {
        if (! is_resource($this->socket)) {
            throw new RuntimeException('IMAP socket closed.');
        }
        $buf = '';
        while (strlen($buf) < $bytes) {
            $chunk = fread($this->socket, $bytes - strlen($buf));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buf .= $chunk;
        }

        return $buf;
    }

    private function quote(string $value): string
    {
        if (preg_match('/[\r\n\0]/', $value) === 1) {
            throw new RuntimeException('Invalid IMAP argument: control characters are not permitted.');
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    /**
     * @param string[] $lines
     * @return array<int, array<string, mixed>>
     */
    private function parseFetchResponses(array $lines, bool $includeBody = false): array
    {
        $items = [];
        $current = null;

        for ($i = 0, $n = count($lines); $i < $n; $i++) {
            $line = $lines[$i];
            if (preg_match('/^\*\s+\d+\s+FETCH\s+\((.*)$/i', $line, $m)) {
                if ($current !== null) {
                    $items[] = $this->finalizeMessage($current, $includeBody);
                }
                $current = [
                    'meta' => $m[1],
                    'raw' => '',
                ];
                continue;
            }

            if ($current !== null) {
                if ($line === ')') {
                    continue;
                }
                $current['raw'] .= ($current['raw'] === '' ? '' : "\r\n").$line;
            }
        }

        if ($current !== null) {
            $items[] = $this->finalizeMessage($current, $includeBody);
        }

        return $items;
    }

    /**
     * @param array{meta: string, raw: string} $entry
     * @return array<string, mixed>
     */
    private function finalizeMessage(array $entry, bool $includeBody): array
    {
        $meta = $entry['meta'];
        $uid = 0;
        if (preg_match('/\bUID\s+(\d+)/i', $meta, $m)) {
            $uid = (int) $m[1];
        }
        $seen = (bool) preg_match('/\\\\Seen/i', $meta);
        $internalDate = null;
        if (preg_match('/INTERNALDATE\s+"([^"]+)"/i', $meta, $m)) {
            $internalDate = $m[1];
        }

        $raw = $entry['raw'];
        $split = preg_split("/\r?\n\r?\n/", $raw, 2);
        $headerBlock = $split[0] ?? '';
        $bodyBlock = $split[1] ?? '';

        $headers = $this->parseHeaders($headerBlock);
        $subject = $this->decodeMime((string) ($headers['subject'] ?? '(No subject)'));
        $from = $this->decodeMime((string) ($headers['from'] ?? ''));
        $to = $this->decodeMime((string) ($headers['to'] ?? ''));
        $date = (string) ($headers['date'] ?? $internalDate ?? '');
        $messageId = (string) ($headers['message-id'] ?? '');

        $result = [
            'uid' => $uid,
            'seen' => $seen,
            'subject' => $subject,
            'from' => $from,
            'to' => $to,
            'date' => $date,
            'message_id' => $messageId,
        ];

        if ($includeBody) {
            [$textBody, $htmlBody] = $this->extractBodies($headers, $bodyBlock);
            $result['text_body'] = $textBody;
            $result['html_body'] = $htmlBody !== null ? $this->sanitizeHtml($htmlBody) : null;
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function parseHeaders(string $block): array
    {
        $unfolded = preg_replace("/\r?\n[ \t]+/", ' ', $block) ?? $block;
        $headers = [];
        foreach (preg_split("/\r?\n/", $unfolded) ?: [] as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $pos)));
            $val = trim(substr($line, $pos + 1));
            $headers[$name] = $val;
        }

        return $headers;
    }

    private function decodeMime(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $decoded = @mb_decode_mimeheader($value);

        return is_string($decoded) && $decoded !== '' ? $decoded : $value;
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: string, 1: ?string}
     */
    private function extractBodies(array $headers, string $body): array
    {
        $contentType = strtolower($headers['content-type'] ?? 'text/plain');
        $encoding = strtolower($headers['content-transfer-encoding'] ?? '');

        if (str_contains($contentType, 'multipart/') && preg_match('/boundary="?([^";\s]+)"?/i', $headers['content-type'] ?? '', $m)) {
            $boundary = $m[1];
            $parts = explode('--'.$boundary, $body);
            $text = '';
            $html = null;

            foreach ($parts as $part) {
                $part = ltrim($part, "\r\n");
                if ($part === '' || str_starts_with($part, '--')) {
                    continue;
                }
                $sub = preg_split("/\r?\n\r?\n/", $part, 2);
                if (count($sub) < 2) {
                    continue;
                }
                $subHeaders = $this->parseHeaders($sub[0]);
                [$subText, $subHtml] = $this->extractBodies($subHeaders, $sub[1]);
                if ($subText !== '' && $text === '') {
                    $text = $subText;
                }
                if ($subHtml !== null && $html === null) {
                    $html = $subHtml;
                }
            }

            return [$text, $html];
        }

        $decoded = $this->decodeTransfer($body, $encoding);
        if (str_contains($contentType, 'text/html')) {
            return [trim(strip_tags($decoded)), $decoded];
        }

        return [trim($decoded), null];
    }

    private function decodeTransfer(string $body, string $encoding): string
    {
        if (str_contains($encoding, 'base64')) {
            $res = base64_decode(trim($body), true);

            return $res !== false ? $res : $body;
        }
        if (str_contains($encoding, 'quoted-printable')) {
            return quoted_printable_decode($body);
        }

        return $body;
    }

    private function sanitizeHtml(string $html): string
    {
        if ($html === '') {
            return '';
        }

        $prev = libxml_use_internal_errors(true);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $loaded = @$dom->loadHTML(
            '<?xml encoding="utf-8" ?>'.$html,
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (! $loaded) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        foreach (['script', 'iframe', 'object', 'embed', 'form', 'base', 'meta', 'link', 'svg'] as $tag) {
            $nodes = $dom->getElementsByTagName($tag);
            for ($i = $nodes->length - 1; $i >= 0; $i--) {
                $node = $nodes->item($i);
                $node?->parentNode?->removeChild($node);
            }
        }

        $xpath = new \DOMXPath($dom);
        /** @var \DOMElement $el */
        foreach ($xpath->query('//*') ?: [] as $el) {
            if (! $el->hasAttributes()) {
                continue;
            }
            $toRemove = [];
            foreach ($el->attributes as $attr) {
                $name = strtolower($attr->nodeName);
                $val = strtolower(trim(preg_replace('/[\x00-\x20]+/', '', $attr->nodeValue) ?? ''));
                if (str_starts_with($name, 'on') || $name === 'srcdoc') {
                    $toRemove[] = $attr->nodeName;
                } elseif (in_array($name, ['href', 'src', 'action', 'formaction', 'xlink:href'], true)
                    && (str_starts_with($val, 'javascript:') || str_starts_with($val, 'vbscript:') || str_starts_with($val, 'data:text/html'))) {
                    $toRemove[] = $attr->nodeName;
                }
            }
            foreach ($toRemove as $attrName) {
                $el->removeAttribute($attrName);
            }
        }

        $clean = $dom->saveHTML();

        return is_string($clean)
            ? (string) preg_replace('/^<\?xml encoding="utf-8" \?>/i', '', $clean)
            : '';
    }
}
