<?php

/** Regression coverage for complete and interrupted IMAP replies. */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class Hm_Test_IMAP_Read extends TestCase {
    private function runCase(array $input): array {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', APP_PATH.'tests/phpunit/imap_read_runner.php', json_encode($input, JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $error);
        $this->assertDoesNotMatchRegularExpression('/PHP (Warning|Notice|Fatal error):|Passing null to parameter/', $error);
        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertOutcome(array $input, array $expected): void {
        $observed = $this->runCase($input);
        $context = json_encode($observed, JSON_THROW_ON_ERROR);
        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, $observed, $context);
            $this->assertSame($value, $observed[$key], $context);
        }
    }

    public static function fetchCases(): array {
        return PolicyCases::forPolicy('imap-interrupted-message-fetch');
    }

    #[DataProvider('fetchCases')]
    public function testInterruptedFetch(array $case): void {
        $this->assertOutcome($case['input'] + ['operation' => 'fetch'], $case['expected']);
    }

    public static function readCases(): array {
        $stoppedResponse = ['result' => [], 'state' => 'disconnected'];
        $stoppedFetch = ['cached' => false, 'state' => 'disconnected'];
        $streamHeader = "* 1 FETCH (BODY[1] {1200}\r\n";
        $greeting = "* OK ready\r\n";
        $list = "* CAPABILITY IMAP4rev1\r\nA1 OK done\r\n* LIST () \"/\" \"INBOX\"";
        $failedCommand = ['result' => false, 'state' => 'disconnected'];
        return [
            'empty header literal during message listing' => [
                ['operation' => 'headers', 'reply' => "* 1 FETCH (UID 1 BODY[HEADER.FIELDS (SUBJECT)] {14}\r\n"],
                ['result' => [], 'state' => 'disconnected'],
            ],
            'interrupted SPECIAL-USE folder literal' => [
                ['operation' => 'special-list', 'reply' => "* LIST (\\Sent) \"/\" {9}\r\nSent"],
                ['folders' => [], 'state' => 'disconnected'],
            ],
            'interrupted NAMESPACE must not synthesize INBOX' => [
                ['operation' => 'list', 'reply' => "* CAPABILITY IMAP4rev1 NAMESPACE\r\nA1 OK done\r\n* NAMESPACE ((\"\" \"/\")) NIL NIL\r\nA2 OK cut"],
                ['folders' => [], 'cached' => false, 'state' => 'disconnected'],
            ],
            'interrupted LIST without CHILDREN' => [
                ['operation' => 'list', 'reply' => $list],
                ['folders' => [], 'cached' => false, 'state' => 'disconnected'],
            ],
            'LIST loses its connection after a complete folder row' => [
                ['operation' => 'list', 'reply' => $list."\r\nA2 OK cut"],
                ['folders' => [], 'cached' => false, 'state' => 'disconnected'],
            ],
            'complete LIST without CHILDREN' => [
                ['operation' => 'list', 'reply' => $list."\r\nA2 OK done\r\n"],
                ['folders' => ['INBOX'], 'cached' => true, 'state' => 'connected'],
            ],
            'interrupted CREATE' => [['operation' => 'create', 'reply' => 'A1 NO den'], $failedCommand],
            'interrupted RENAME' => [['operation' => 'rename', 'reply' => 'A1 NO den'], $failedCommand],
            'interrupted DELETE' => [
                ['operation' => 'delete', 'reply' => "* CAPABILITY IMAP4rev1\r\nA1 OK caps\r\nA2 OK listed\r\nA3 NO den"],
                $failedCommand,
            ],
            'closed handle' => [['operation' => 'response', 'reply' => '', 'end' => 'closed'], $stoppedResponse],
            'empty EOF' => [['operation' => 'response', 'reply' => ''], $stoppedResponse],
            'empty timeout' => [['operation' => 'response', 'reply' => '', 'end' => 'timeout'], $stoppedResponse],
            'partial tagged reply at timeout' => [
                ['operation' => 'response', 'reply' => 'A1 OK partial', 'end' => 'timeout'],
                $stoppedResponse,
            ],
            'read returns false before EOF' => [
                ['operation' => 'response', 'reply' => '', 'end' => 'nonblocking'],
                $stoppedResponse,
            ],
            'literal first read hits timeout' => [
                ['operation' => 'fetch', 'reply' => "* 1 FETCH (BODY[1] {40}\r\n", 'end' => 'timeout'],
                ['body' => ''] + $stoppedFetch,
            ],
            'literal continuation hits timeout' => [
                ['operation' => 'fetch', 'reply' => "* 1 FETCH (BODY[1] {40}\r\nfirst line\r\n", 'end' => 'timeout'],
                ['body' => 'first line'] + $stoppedFetch,
            ],
            'literal zero survives a timeout without another read' => [
                ['operation' => 'fetch', 'reply' => "* 1 FETCH (BODY[1] {40}\r\n0", 'end' => 'timeout'],
                ['body' => '0', 'reads' => 2] + $stoppedFetch,
            ],
            'interrupted FETCH with structure lookup' => [
                ['operation' => 'fetch', 'reply' => "* 1 FETCH (BODY[1] {40}\r\npart", 'structure' => true],
                ['body' => 'part', 'closed' => true, 'wire' => "A1 UID FETCH 1 BODY[1]\r\n"] + $stoppedFetch,
            ],
            'oversize literal drain hits timeout' => [
                ['operation' => 'fetch', 'reply' => "* 1 FETCH (BODY[1] {40}\r\nabc\r\ndef\r\nA1 OK\r\n", 'max' => 31, 'end' => 'timeout'],
                ['body' => "abc\r\ndef"] + $stoppedFetch,
            ],
            'truncated stream header' => [
                ['operation' => 'stream', 'reply' => rtrim($streamHeader)],
                ['size' => false, 'state' => 'disconnected'],
            ],
            'stream header stops at the read limit without a newline' => [
                ['operation' => 'stream', 'reply' => str_repeat('x', 1023), 'end' => 'nonblocking'],
                ['size' => false, 'state' => 'disconnected'],
            ],
            'stream first read yields no bytes' => [
                ['operation' => 'stream', 'reply' => $streamHeader, 'end' => 'nonblocking'],
                ['size' => '1200', 'chunks' => [false, false], 'state' => 'disconnected'],
            ],
            'continued stream returns partial content once' => [
                ['operation' => 'stream', 'reply' => $streamHeader.str_repeat('x', 1100)],
                ['size' => '1200', 'chunks' => [str_repeat('x', 1100), false], 'state' => 'disconnected'],
            ],
            'partial stream preserves a single zero byte' => [
                ['operation' => 'stream', 'reply' => $streamHeader.'0'],
                ['size' => '1200', 'chunks' => ['0', false], 'state' => 'disconnected'],
            ],
            'stream excludes protocol text after the literal at EOF' => [
                ['operation' => 'stream', 'reply' => "* 1 FETCH (UID 1 BODY[1] {5}\r\nhello)"],
                ['chunks' => ['hello', false], 'state' => 'disconnected'],
            ],
            'stream counts bytes across lines' => [
                ['operation' => 'stream', 'reply' => "* 1 FETCH (BODY[1] {6}\r\né\r\nab)\r\nA1 OK done\r\n"],
                ['chunks' => ["é\r\n", 'ab'], 'state' => 'connected'],
            ],
            'stream treats a tagged-looking line as content' => [
                ['operation' => 'stream', 'reply' => "* 1 FETCH (BODY[1] {7}\r\nA1 OK\r\n)\r\nA1 OK done\r\n"],
                ['chunks' => ["A1 OK\r\n", false], 'state' => 'connected'],
            ],
            'stream stops at a full buffer on the byte boundary' => [
                ['operation' => 'stream', 'reply' => "* 1 FETCH (BODY[1] {1023}\r\n".str_repeat('x', 1023), 'end' => 'nonblocking'],
                ['chunks' => [str_repeat('x', 1023), false], 'reads' => 2, 'state' => 'connected'],
            ],
            'APPEND declines an unterminated continuation' => [
                ['operation' => 'append', 'reply' => '+ ready'],
                ['result' => false, 'state' => 'disconnected'],
            ],
            'APPEND declines a partial continuation before EOF' => [
                ['operation' => 'append', 'reply' => '+ cut', 'end' => 'nonblocking'],
                ['result' => false, 'state' => 'disconnected'],
            ],
            'response limit cannot publish a buffer as a completion' => [
                ['operation' => 'response', 'reply' => "A1 OK truncated\r\n", 'raw' => true, 'max' => 6, 'line_length' => 9],
                ['result' => [], 'reads' => 1, 'state' => 'connected'],
            ],
            'CRAM greeting ends before the line is complete' => [
                ['operation' => 'cram', 'reply' => '* OK partial'],
                ['result' => false, 'state' => 'disconnected', 'wire' => ''],
            ],
            'CRAM greeting stops at the read limit without a newline' => [
                ['operation' => 'cram', 'reply' => str_repeat('x', 1023), 'end' => 'nonblocking'],
                ['result' => false, 'state' => 'disconnected', 'wire' => ''],
            ],
            'CRAM challenge ends before the line is complete' => [
                ['operation' => 'cram', 'reply' => $greeting.'+ YQ=='],
                ['result' => false, 'state' => 'disconnected', 'wire' => "A1 AUTHENTICATE CRAM-MD5\r\n"],
            ],
            'complete reply assembled across reads' => [
                ['operation' => 'response', 'reply' => "* 3 EXISTS\r\nA1 OK completed\r\n", 'line_length' => 9],
                ['result' => [['*', '3', 'EXISTS'], ['A1', 'OK', 'completed']], 'state' => 'connected'],
            ],
            'complete FETCH body is cached' => [
                ['operation' => 'fetch', 'reply' => "* 1 FETCH (BODY[1] {5}\r\nhello)\r\nA1 OK fetched\r\n", 'repeat' => true],
                ['body' => 'hello', 'cached' => true, 'repeated_body' => 'hello', 'wire' => "A1 UID FETCH 1 BODY[1]\r\n"],
            ],
            'complete stream ends at the declared size' => [
                ['operation' => 'stream', 'reply' => "* 1 FETCH (BODY[1] {5}\r\nabc\r\n)\r\nA1 OK fetched\r\n"],
                ['size' => '5', 'chunks' => ["abc\r\n", false], 'state' => 'connected'],
            ],
            'complete APPEND continuation is accepted' => [
                ['operation' => 'append', 'reply' => "+ ready\r\n"],
                ['result' => true, 'state' => 'connected'],
            ],
            'LOGOUT reads the server goodbye before disconnecting' => [
                ['operation' => 'logout', 'reply' => "* BYE closing\r\nA1 OK logged out\r\n"],
                ['responses' => [['* BYE closing']], 'state' => 'disconnected'],
            ],
            'complete CRAM exchange when CAPABILITY was skipped' => [
                ['operation' => 'cram', 'reply' => $greeting."+ YQ==\r\nA1 OK authenticated\r\n"],
                ['result' => true, 'state' => 'authenticated', 'answered' => true],
            ],
            'complete CRAM exchange after CAPABILITY consumed the greeting' => [
                [
                    'operation' => 'cram',
                    'no_caps' => false,
                    'reply' => $greeting."* CAPABILITY IMAP4rev1 AUTH=CRAM-MD5\r\nA1 OK caps\r\n"
                        ."+ YQ==\r\nA2 OK authenticated\r\n* CAPABILITY IMAP4rev1\r\nA3 OK caps\r\n",
                ],
                ['result' => true, 'state' => 'authenticated', 'answered' => true],
            ],
        ];
    }

    #[DataProvider('readCases')]
    public function testSocketReads(array $input, array $expected): void {
        $this->assertOutcome($input, $expected);
    }
}
