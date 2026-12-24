<?php

declare(strict_types=1);

namespace OCA\Memories\Tests\Unit;

use OCA\Memories\Controller\DownloadController;
use OCA\Memories\Service\ResumableZip;
use OCP\ICache;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @covers \OCA\Memories\Controller\DownloadController
 * @covers \OCA\Memories\Service\ResumableZip
 */
final class ResumableZipTest extends TestCase
{
    private const FILES = ['a.jpg' => 'hello', 'empty.txt' => '', 'Süden ☀.jpg' => "\0\1\2 world"];

    public function testArchiveIsReadable(): void
    {
        $data = $this->read($this->zip());
        self::assertSame($this->zip()->size(), \strlen($data));

        $path = tempnam(sys_get_temp_dir(), 'zip');

        try {
            file_put_contents($path, $data);
            $archive = new \ZipArchive();
            self::assertTrue($archive->open($path));
            self::assertSame(\count(self::FILES), $archive->numFiles);
            foreach (self::FILES as $name => $content) {
                self::assertSame($content, $archive->getFromName($name));
            }
            $archive->close();
        } finally {
            unlink($path);
        }
    }

    public function testEveryRangeMatchesFullArchive(): void
    {
        $zip = $this->zip();
        $data = $this->read($zip);
        $size = \strlen($data);

        for ($start = 0; $start < $size; ++$start) {
            // New instance, as for a resumed request
            self::assertSame(substr($data, $start), $this->read($this->zip(), $start));
            self::assertSame(substr($data, $start, 7), $this->read($zip, $start, min($start + 6, $size - 1)));
        }
    }

    public function testChangedSizeFails(): void
    {
        foreach (['hell', 'hello!'] as $content) {
            try {
                $this->read($this->zip(), 0, null, ['a.jpg' => $content] + self::FILES);
                self::fail('Expected exception');
            } catch (\Exception $e) {
                self::assertSame('Unexpected file size: a.jpg', $e->getMessage());
            }
        }
    }

    public function testEtagDependsOnContent(): void
    {
        self::assertSame($this->zip()->etag(), $this->zip()->etag());
        self::assertNotSame($this->zip()->etag(), $this->zip('v2')->etag());
    }

    public function testParseRange(): void
    {
        self::assertSame([], DownloadController::parseRange('', 100));
        self::assertSame([], DownloadController::parseRange('bytes=-', 100));
        self::assertSame([], DownloadController::parseRange('bytes=a-b', 100));
        self::assertSame([0, 99], DownloadController::parseRange('bytes=0-', 100));
        self::assertSame([40, 99], DownloadController::parseRange('bytes=40-200', 100));
        self::assertSame([10, 19], DownloadController::parseRange('bytes=10-19, 30-39', 100));
        self::assertSame([95, 99], DownloadController::parseRange('bytes=-5', 100));
        self::assertNull(DownloadController::parseRange('bytes=100-', 100));
        self::assertNull(DownloadController::parseRange('bytes=20-10', 100));
        self::assertNull(DownloadController::parseRange('bytes=-0', 100));
    }

    private function zip(string $version = 'v1'): ResumableZip
    {
        $entries = [];
        foreach (self::FILES as $name => $content) {
            $entries[] = ['key' => "{$name}-{$version}", 'name' => $name, 'size' => \strlen($content), 'mtime' => 1678042697];
        }

        return new ResumableZip($entries, $this->createStub(ICache::class));
    }

    /**
     * @param array<string, string> $files
     */
    private function read(ResumableZip $zip, int $start = 0, ?int $end = null, array $files = self::FILES): string
    {
        $open = static function (int $i) use ($files) {
            $stream = fopen('php://memory', 'rw+');
            fwrite($stream, $files[array_keys(self::FILES)[$i]]);
            rewind($stream);

            return $stream;
        };

        return implode('', iterator_to_array($zip->stream($start, $end ?? $zip->size() - 1, $open), false));
    }
}
