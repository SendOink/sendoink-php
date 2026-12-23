<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use SendOink\Attachment;
use SendOink\ErrorCode;
use SendOink\Exceptions\InvalidCallException;
use SendOink\Tests\TestCase;

final class AttachmentTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/sendoink-tests-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->folder.'/*') ?: []);
        rmdir($this->folder);
    }

    public function test_the_bytes_of_a_file_go_as_they_are(): void
    {
        $bytes = implode('', array_map(chr(...), range(0, 255)));
        file_put_contents("{$this->folder}/fatura nº 7.pdf", $bytes);

        $attachment = Attachment::fromFile("{$this->folder}/fatura nº 7.pdf");
        self::assertSame(['filename' => 'fatura nº 7.pdf', 'content' => base64_encode($bytes)], $attachment);

        $client = $this->clientOf(self::ACCEPTED);
        $client->emails->send(self::EMAIL + ['attachments' => [$attachment]]);

        $sent = json_decode((string) $this->api()->seen()[0]['body'], true);
        self::assertSame($bytes, base64_decode($sent['attachments'][0]['content'], true));
    }

    public function test_the_name_the_type_and_the_id_are_the_callers_when_given(): void
    {
        file_put_contents("{$this->folder}/phpA1B2", 'GIF89a');

        self::assertSame(
            ['filename' => 'logo.gif', 'content' => 'R0lGODlh', 'content_type' => 'image/gif', 'content_id' => 'logo'],
            Attachment::fromFile("{$this->folder}/phpA1B2", 'logo.gif', 'image/gif', 'logo'),
        );
        self::assertSame(
            ['filename' => 'logo.gif', 'content' => 'R0lGODlh', 'content_type' => 'image/gif', 'content_id' => 'logo'],
            Attachment::fromBytes('GIF89a', 'logo.gif', contentType: 'image/gif', contentId: 'logo'),
        );
    }

    public function test_the_name_is_the_end_of_the_path_whatever_the_locale(): void
    {
        $before = setlocale(LC_ALL, '0');
        setlocale(LC_ALL, 'C');
        file_put_contents("{$this->folder}/été.txt", 'x');

        try {
            self::assertSame('été.txt', Attachment::fromFile("{$this->folder}/été.txt")['filename']);
            self::assertSame('été.txt', Attachment::fromFile("{$this->folder}/../".basename($this->folder).'/été.txt')['filename']);
        } finally {
            setlocale(LC_ALL, (string) $before);
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            self::assertSame('été.txt', Attachment::fromFile(str_replace('/', '\\', $this->folder).'\\été.txt')['filename']);
        }
    }

    /**
     * What the API says of it is the API's to say: only a file that cannot be read is refused here.
     */
    public function test_a_file_with_nothing_in_it_can_be_read(): void
    {
        touch("{$this->folder}/today.csv");

        self::assertSame(['filename' => 'today.csv', 'content' => ''], Attachment::fromFile("{$this->folder}/today.csv"));
    }

    public function test_what_cannot_be_read_is_an_exception_and_not_an_empty_file(): void
    {
        foreach (["{$this->folder}/not-there.pdf", $this->folder, '', 'https://acme.com/invoice.pdf', "a\0b"] as $path) {
            $exception = self::thrownBy(fn () => Attachment::fromFile($path));

            self::assertInstanceOf(InvalidCallException::class, $exception);
            self::assertSame(ErrorCode::INVALID_REQUEST, $exception->errorCode);
            self::assertSame("The file to attach cannot be read: {$path}", $exception->getMessage());
        }
    }
}
