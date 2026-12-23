<?php

declare(strict_types=1);

namespace SendOink\Tests\Support;

/**
 * The server of server.php, and one play of it: the answers a test wants, and the requests it got.
 */
final class FakeApi
{
    private static ?self $shared = null;

    /** @var resource */
    private $process;

    private readonly int $port;

    private readonly string $scheme;

    private string $play = '';

    public static function shared(): self
    {
        return self::$shared ??= new self;
    }

    /**
     * @param  bool  $isOld  Whether it speaks TLS 1.1 and nothing newer.
     */
    public function __construct(?string $certificate = null, private readonly bool $isOld = false)
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__.'/server.php', ...($certificate === null ? [] : [$certificate]), ...($isOld ? ['old'] : [])],
            [1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
        );

        if ($process === false || ($port = (int) fgets($pipes[1])) === 0) {
            throw new \RuntimeException('The server of the tests did not start.');
        }

        $this->process = $process;
        $this->port = $port;
        $this->scheme = $certificate === null ? 'http' : 'https';
    }

    public function __destruct()
    {
        proc_terminate($this->process);
    }

    /**
     * Begins a play, and gives the address to point a client at. The last answer is given to whatever comes after it.
     *
     * @param  array{do?: string, status?: int, headers?: array<string, string|list<string>>, body?: string}  ...$answers
     */
    public function plays(array ...$answers): string
    {
        $this->play = bin2hex(random_bytes(6));

        $this->ask('POST', "/_/play/{$this->play}", (string) json_encode(array_map(static function (array $answer): array {
            $lines = [];

            foreach ($answer['headers'] ?? [] as $name => $values) {
                foreach ((array) $values as $value) {
                    $lines[] = [$name, $value];
                }
            }

            return ['headers' => $lines, 'body' => base64_encode($answer['body'] ?? '')] + $answer;
        }, $answers)));

        return $this->address().'/'.$this->play;
    }

    /**
     * What came in this play, or in another, in order.
     *
     * @return list<array{line: string, headers: array<string, list<string>>, body: ?string, hash: string, length: int, connection: int, at: float}>
     */
    public function seen(?string $play = null): array
    {
        $play ??= $this->play;
        $seen = json_decode($this->ask('GET', "/_/seen/{$play}"), true);

        return array_map(static fn (array $request): array => ['body' => $request['body'] === null ? null : base64_decode($request['body'])] + $request, $seen);
    }

    public function address(): string
    {
        return "{$this->scheme}://127.0.0.1:{$this->port}";
    }

    private function ask(string $method, string $path, string $body = ''): string
    {
        $answer = file_get_contents($this->address().$path, context: stream_context_create([
            'http' => ['method' => $method, 'content' => $body, 'header' => "Content-Type: application/json\r\nConnection: close", 'timeout' => 10],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false] + ($this->isOld ? ['crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT, 'ciphers' => 'ALL:@SECLEVEL=0'] : []),
        ]));

        return $answer === false ? throw new \RuntimeException('The server of the tests does not answer.') : $answer;
    }
}
