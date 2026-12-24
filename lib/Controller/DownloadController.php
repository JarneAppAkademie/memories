<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2022 Varun Patil <radialapps@gmail.com>
 * @author Varun Patil <radialapps@gmail.com>
 * @license AGPL-3.0-or-later
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace OCA\Memories\Controller;

use OCA\Memories\Exceptions;
use OCA\Memories\Service\ResumableZip;
use OCA\Memories\Util;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\File;
use OCP\ICache;
use OCP\ITempManager;
use OCP\Security\ISecureRandom;

final class DownloadController extends GenericApiController
{
    private const HANDLE_TTL = 24 * 60 * 60;

    /**
     * Request to download one or more files.
     *
     * @param int[] $files List of file IDs
     */
    #[NoAdminRequired]
    #[PublicPage]
    public function request(array $files): Http\Response
    {
        return Util::guardEx(function () use ($files) {
            $handle = $this->createHandle('memories', $files);

            return new JSONResponse(['handle' => $handle]);
        });
    }

    /**
     * Get a handle for downloading files.
     *
     * @param string $name  Name of zip file
     * @param int[]  $files List of file IDs
     */
    public function createHandle(string $name, array $files): string
    {
        // 86 alphanumeric chars ≈ 512 bits of entropy (86 * log2(62))
        $handle = $this->secureRandom->generate(86, ISecureRandom::CHAR_ALPHANUMERIC);
        $cache = $this->getCache();
        if (null !== $cache->get($handle)) {
            throw new \Exception('Download handle collision');
        }

        $cache->set($handle, [$name, $files, $this->userSession->getUser()?->getUID()], self::HANDLE_TTL);

        return $handle;
    }

    /**
     * Download one or more files.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[PublicPage]
    public function file(string $handle): Http\Response
    {
        return Util::guardEx(function () use ($handle) {
            // Keep the handle until it expires, resuming a download needs it
            $info = $this->getCache()->get($handle);
            if (null === $info) {
                throw Exceptions::NotFound('handle');
            }

            // Session may have expired before resuming
            if ($info[2] !== $this->userSession->getUser()?->getUID()) {
                throw Exceptions::NotLoggedIn();
            }

            $name = $info[0].'-'.date('YmdHis');
            $fileIds = $info[1];

            /** @var int[] $fileIds */
            $fileIds = array_values(array_filter(array_map('intval', $fileIds), static fn ($id) => $id > 0));

            // Check if we have any valid ids
            if (0 === \count($fileIds)) {
                throw Exceptions::NotFound('file IDs');
            }

            // Download single file
            if (1 === \count($fileIds)) {
                return $this->one($fileIds[0], false);
            }

            // Download multiple files
            return $this->multiple($name, $fileIds);
        });
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[PublicPage]
    public function one(int $fileid, bool $inline = true): Http\Response
    {
        return Util::guardExDirect(function (Http\IOutput $out) use ($fileid, $inline) {
            $file = $this->fs->getUserFile($fileid);

            // Check if we're allowed to download the file
            if (!$this->fs->canDownload($file)) {
                throw new \Exception("Download forbidden: {$file->getName()}");
            }

            // Get file reading parameters
            $size = (int) $file->getSize();
            $mimeType = $file->getMimeType();
            $isMedia = str_starts_with($mimeType, 'video/') || str_starts_with($mimeType, 'audio/');
            $etag = $file->getEtag();

            $range = $this->sendRange($out, $size, $etag);
            if (null === $range) {
                return;
            }
            [$seekStart, $seekEnd] = $range;

            // Set headers
            $out->setHeader('Content-Type: '.$mimeType);

            // Range-seeking media players need a validator and permission to cache
            if ($etag) {
                $out->setHeader('ETag: "'.$etag.'"');
            }
            if ($mtime = $file->getMTime()) {
                $out->setHeader('Last-Modified: '.gmdate('D, d M Y H:i:s', $mtime).' GMT');
            }
            $out->setHeader('Cache-Control: private, max-age=3600');

            // Play media inline for in-browser playback; force a download for everything else
            $filename = str_replace('"', '\"', $file->getName());
            $disposition = $isMedia && $inline ? 'inline' : 'attachment';
            $out->setHeader("Content-Disposition: {$disposition}; filename=\"{$filename}\"");

            // Prevent output from being buffered
            $out->setHeader('X-Accel-Buffering: no');

            // Quit if HEAD request or empty file
            if ('HEAD' === $this->request->getMethod() || 0 === $size) {
                return;
            }

            // Open file to send
            $res = $file->fopen('rb');
            if (false === $res) {
                throw new \Exception('Failed to open file on disk');
            }

            // Seek to start if not zero
            if ($seekStart > 0) {
                fseek($res, $seekStart);
            }

            // Handle aborts manually
            ignore_user_abort(true);

            // Send 1MB at a time
            // But send 256KB initially in case loading metadata only
            $chunkRead = 0;

            // Start output buffering
            ob_start();

            // Disable time limit
            @set_time_limit(0);

            while (!feof($res) && $seekStart <= $seekEnd) {
                $lenLeft = $seekEnd - $seekStart + 1;
                $buffer = fread($res, min(1024 * 1024, $lenLeft));
                if (false === $buffer) {
                    break;
                }
                $seekStart += \strlen($buffer);
                $chunkRead += \strlen($buffer);

                // Send buffer
                $out->setOutput($buffer);

                // Flush output if chunk is large enough
                if ($chunkRead > 1024 * 512) {
                    // Check if client disconnected
                    if (CONNECTION_NORMAL !== connection_status() || connection_aborted()) {
                        break;
                    }

                    // Flush output
                    ob_flush();
                    $chunkRead = 0;
                }
            }

            // Flush remaining output
            ob_end_flush();

            // Close file
            fclose($res);
        });
    }

    /**
     * Parse the first range of a Range header.
     *
     * @return null|array{}|array{int, int} First and last byte, empty for the full content, null if not satisfiable
     */
    public static function parseRange(string $header, int $size): ?array
    {
        // Malformed/unrecognized byte-range syntax is ignored per RFC 9110 (falls back to full content)
        if (!preg_match('/^\s*bytes\s*=\s*(\d*)-(\d*)(?:[,\s]|$)/i', $header, $m) || '' === $m[1].$m[2]) {
            return [];
        }

        // Suffix range: last N bytes
        if ('' === $m[1]) {
            $length = (int) $m[2];

            return $length > 0 && $size > 0 ? [max(0, $size - $length), $size - 1] : null;
        }

        $start = (int) $m[1];
        $end = '' === $m[2] ? $size - 1 : (int) $m[2];

        return $start <= $end && $start < $size ? [$start, min($end, $size - 1)] : null;
    }

    /** Cache for download handles. */
    private function getCache(): ICache
    {
        return $this->cacheFactory->createDistributed('memories:downloads');
    }

    /**
     * Send the headers for the requested range of the content.
     *
     * @return null|array{int, int} First and last byte to send, null if not satisfiable
     */
    private function sendRange(Http\IOutput $out, int $size, string $etag): ?array
    {
        $out->setHeader('Accept-Ranges: bytes');

        $header = $this->request->getHeader('Range');

        // Content changed since the partial download, start over
        $ifRange = $this->request->getHeader('If-Range');
        if (str_starts_with($ifRange, '"') && $ifRange !== "\"{$etag}\"") {
            $header = '';
        }

        $range = self::parseRange($header, $size);
        if (null === $range) {
            $out->setHeader('HTTP/1.1 416 Range Not Satisfiable');
            $out->setHeader("Content-Range: bytes */{$size}");
            $out->setHeader('Content-Length: 0');

            return null;
        }

        if ([] === $range) {
            $out->setHeader("Content-Length: {$size}");

            return [0, max(0, $size - 1)];
        }

        [$start, $end] = $range;
        $out->setHeader('HTTP/1.1 206 Partial Content');
        $out->setHeader("Content-Range: bytes {$start}-{$end}/{$size}");
        $out->setHeader('Content-Length: '.(string) ($end - $start + 1));

        return $range;
    }

    /**
     * Download multiple files.
     *
     * @param string    $name    Name of zip file
     * @param list<int> $fileIds
     */
    private function multiple(string $name, array $fileIds): Http\Response
    {
        return Util::guardExDirect(function (Http\IOutput $out) use ($name, $fileIds) {
            // Disable time limit
            @set_time_limit(0);

            // Ensure we can abort the request if user stops it
            ignore_user_abort(true);

            [$entries, $sources] = $this->getZipEntries($fileIds);
            $zip = new ResumableZip($entries, $this->getCache());
            $etag = $zip->etag();

            $range = $this->sendRange($out, $zip->size(), $etag);
            if (null === $range) {
                return;
            }

            $filename = rawurlencode("{$name}.zip");
            $out->setHeader('Content-Type: application/zip');
            $out->setHeader("Content-Disposition: attachment; filename*=UTF-8''{$filename}; filename=\"{$filename}\"");
            $out->setHeader("ETag: \"{$etag}\"");
            $out->setHeader('Cache-Control: private, no-cache');
            $out->setHeader('X-Accel-Buffering: no');

            // Quit if HEAD request
            if ('HEAD' === $this->request->getMethod()) {
                return;
            }

            // Compression or buffering would break the content length or memory limit
            @ini_set('zlib.output_compression', 'Off');
            while (@ob_end_clean()) {
            }

            /** @var ITempManager for clearing temp files */
            $tempManager = \OC::$server->get(ITempManager::class);

            $current = 0;
            $open = static function (int $i) use ($sources, $tempManager, &$current) {
                $current = $i;
                $tempManager->clean();

                $source = $sources[$i];
                if ($source instanceof File) {
                    $stream = $source->fopen('rb');
                } else {
                    $stream = fopen('php://memory', 'rw+');
                    fwrite($stream, $source);
                    rewind($stream);
                }

                return $stream ?: throw new \Exception('Failed to open file');
            };

            try {
                foreach ($zip->stream($range[0], $range[1], $open) as $data) {
                    $out->setOutput($data);
                    if (connection_aborted()) {
                        break;
                    }
                }
            } catch (\Exception $e) {
                // The size is already sent, so the download can only be cut off here.
                // This changes the ETag; resuming starts over with an error file instead.
                $this->getCache()->set("failed-{$entries[$current]['key']}", $e->getMessage(), 60 * 60);
                $this->logger->error("Zip download failed at {$entries[$current]['name']}: {$e->getMessage()}", ['exception' => $e]);
            } finally {
                $tempManager->clean();
            }
        });
    }

    /**
     * Get the zip entries and their sources: a file or the text of an error file.
     *
     * @param list<int> $fileIds
     *
     * @return array{list<array{key: string, name: string, size: int, mtime: int}>, list<File|string>}
     */
    private function getZipEntries(array $fileIds): array
    {
        $cache = $this->getCache();
        $entries = $sources = $used = [];

        foreach ($fileIds as $fileId) {
            $name = (string) $fileId;

            try {
                // This checks permissions
                $source = $this->fs->getUserFile($fileId);
                $name = $source->getName();

                // Check if we're allowed to download the file
                if (!$this->fs->canDownload($source)) {
                    throw new \Exception("Download forbidden: {$name}");
                }

                // The file cache may be outdated, but the size must be exact
                $storage = $source->getStorage();
                $size = $storage->isLocal() ? $storage->filesize($source->getInternalPath()) : false;
                $size = (int) (false === $size ? $source->getSize() : $size);

                $mtime = $source->getMTime();
                $key = "{$fileId}-{$source->getEtag()}-{$size}";

                /** @var ?string $error */
                $error = $cache->get("failed-{$key}");
                if (null !== $error) {
                    throw new \Exception($error);
                }
            } catch (\Exception $e) {
                // Add a text file with the error message
                $source = $e->getMessage();
                $name .= '_error.txt';
                $size = \strlen($source);
                $mtime = 0;
                $key = sha1($source);
            }

            $entries[] = ['key' => $key, 'name' => self::uniqueName($name, $used), 'size' => $size, 'mtime' => $mtime];
            $sources[] = $source;
        }

        return [$entries, $sources];
    }

    /**
     * Add a number before the extension if the name is already used.
     *
     * @param array<string, true> $used
     */
    private static function uniqueName(string $name, array &$used): string
    {
        $dot = strrpos($name, '.') ?: \strlen($name);
        $unique = $name;
        for ($i = 1; isset($used[mb_strtolower($unique)]); ++$i) {
            $unique = substr($name, 0, $dot)." ({$i})".substr($name, $dot);
        }
        $used[mb_strtolower($unique)] = true;

        return $unique;
    }
}
