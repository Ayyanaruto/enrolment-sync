<?php
declare(strict_types=1);

namespace App\Tests\Integration;

/**
 * Starts the real API with PHP's built-in server and talks to it over HTTP.
 */
final class ApiTest extends DatabaseTestCase
{
    /** @var resource|null */
    private static $server = null;
    private static string $baseUrl = '';

    public static function setUpBeforeClass(): void
    {
        $port = random_int(20000, 40000);
        self::$baseUrl = "http://127.0.0.1:{$port}";

        $command = sprintf(
            'exec php -d upload_max_filesize=100M -d post_max_size=100M -S 127.0.0.1:%d %s',
            $port,
            escapeshellarg(__DIR__ . '/../../public/index.php'),
        );
        $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::$server = $process === false ? null : $process;

        for ($i = 0; $i < 50; $i++) {
            if (@file_get_contents(self::$baseUrl . '/health') !== false) {
                return;
            }
            usleep(100_000);
        }
        self::fail('API server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    /** @return array{status: int, body: string, headers: list<string>} */
    private function request(string $method, string $path, ?string $uploadFile = null): array
    {
        $options = ['method' => $method, 'ignore_errors' => true, 'header' => ''];

        if ($uploadFile !== null) {
            $boundary = bin2hex(random_bytes(8));
            $options['header'] = "Content-Type: multipart/form-data; boundary={$boundary}\r\n";
            $options['content'] = "--{$boundary}\r\n"
                . 'Content-Disposition: form-data; name="file"; filename="' . basename($uploadFile) . "\"\r\n"
                . "Content-Type: text/csv\r\n\r\n"
                . file_get_contents($uploadFile) . "\r\n"
                . "--{$boundary}--\r\n";
        }

        $body = (string) file_get_contents(self::$baseUrl . $path, false, stream_context_create(['http' => $options]));
        /** @var list<string> $headers */
        $headers = $http_response_header ?? [];
        preg_match('#HTTP/\S+ (\d{3})#', $headers[0] ?? '', $m);

        return ['status' => (int) ($m[1] ?? 0), 'body' => $body, 'headers' => $headers];
    }

    /** @return array<string, mixed> */
    private function json(string $body): array
    {
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    private function uploadSample(): string
    {
        $response = $this->request('POST', '/imports', $this->fixture('sample.csv'));
        self::assertSame(201, $response['status'], $response['body']);
        return (string) $this->json($response['body'])['id'];
    }

    public function testUploadBuildsPreviewWithoutWritingEnrolments(): void
    {
        $response = $this->request('POST', '/imports', $this->fixture('sample.csv'));
        $summary = $this->json($response['body']);

        self::assertSame(201, $response['status']);
        self::assertSame('previewed', $summary['status']);
        self::assertSame(['conflict' => 2, 'create' => 32, 'skip' => 2], $this->sorted($summary['counts']));
        self::assertSame(0, $this->rowCount('enrolments'));
    }

    public function testRowsCanBeFiltered(): void
    {
        $id = $this->uploadSample();

        $rows = $this->json($this->request('GET', "/imports/{$id}/rows?action=skip")['body'])['rows'];

        self::assertSame([5, 10], array_column($rows, 'line'));
        self::assertSame(['invalid_email', 'missing_field'], array_column($rows, 'reason'));
    }

    public function testRowsArePaged(): void
    {
        $id = $this->uploadSample();

        $page = $this->json($this->request('GET', "/imports/{$id}/rows?limit=2&after=13")['body']);

        self::assertSame([14, 15], array_column($page['rows'], 'line'));
        self::assertSame(15, $page['next_after']);
    }

    public function testUnknownFilterIsRejected(): void
    {
        $id = $this->uploadSample();

        self::assertSame(400, $this->request('GET', "/imports/{$id}/rows?action=delete")['status']);
    }

    public function testRejectsCsvListsRowsThatNeedFixing(): void
    {
        $id = $this->uploadSample();

        $response = $this->request('GET', "/imports/{$id}/rejects.csv");
        $lines = array_values(array_filter(explode("\n", $response['body'])));

        self::assertSame(200, $response['status']);
        self::assertStringStartsWith('line,reason,message,email', $lines[0]);
        self::assertCount(5, $lines, 'header + 4 rejected rows');
        self::assertStringStartsWith('5,invalid_email,', $lines[1]);
    }

    public function testApplyWritesOnceAndRefusesTwice(): void
    {
        $id = $this->uploadSample();

        $first = $this->request('POST', "/imports/{$id}/apply");
        $second = $this->request('POST', "/imports/{$id}/apply");

        self::assertSame(200, $first['status']);
        self::assertSame('applied', $this->json($first['body'])['status']);
        self::assertSame(32, $this->rowCount('enrolments'));
        self::assertSame(409, $second['status']);
    }

    public function testBadFileGivesClearErrorWithoutServerPaths(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'bad');
        file_put_contents($path, "email,first_name\na@x.com,Ann\n");

        $response = $this->request('POST', '/imports', $path);
        @unlink($path);

        self::assertSame(422, $response['status']);
        self::assertStringContainsString('Missing required columns', $response['body']);
        self::assertStringNotContainsString('uploads', $response['body']);
    }

    public function testUnknownImportIsNotFound(): void
    {
        self::assertSame(404, $this->request('GET', '/imports/00000000-0000-0000-0000-000000000000')['status']);
        self::assertSame(404, $this->request('GET', '/imports/not-a-uuid')['status']);
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function sorted(array $counts): array
    {
        ksort($counts);
        return $counts;
    }
}
