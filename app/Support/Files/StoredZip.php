<?php

namespace App\Support\Files;

use RuntimeException;

/**
 * Writes a ZIP one file at a time, straight from a stream to the disk.
 *
 * PHP's own ZipArchive needs every file on the server before it writes any of
 * them, which for a product's videos is twice the room. This holds none of it:
 * a file is passed on as it is read, a megabyte at a time. Nothing is packed
 * smaller, because pictures and videos already are.
 *
 * It can be put down between two files and picked up again, in another process:
 * {@see entries()} is all it has to be told.
 *
 * @phpstan-type Entry array{name: string, crc: int, bytes: int, at: int, time: int}
 */
class StoredZip
{
    private const CHUNK = 1024 * 1024;

    /** From here on a length or a place needs the larger fields of ZIP64. */
    private const LARGE = 0xFFFFFFFF;

    /** @var resource */
    private $file;

    /** @var int<0, max> */
    private int $at;

    /**
     * @param  list<Entry>  $entries  what an earlier turn had written
     */
    public function __construct(string $path, private array $entries = [])
    {
        $file = fopen($path, $entries === [] ? 'w+b' : 'r+b');

        if ($file === false) {
            throw new RuntimeException('The ZIP could not be opened.');
        }

        $this->file = $file;
        $last = end($entries);
        $this->at = $last === false ? 0 : max(0, $last['at'] + self::headerLength($last['name']) + $last['bytes']);

        // Half a file from a turn that was cut short is written over.
        ftruncate($this->file, $this->at);
        fseek($this->file, $this->at);
    }

    /** @return list<Entry> */
    public function entries(): array
    {
        return $this->entries;
    }

    public function bytes(): int
    {
        return $this->at;
    }

    /**
     * @param  resource|string  $from  a stream, or the bytes themselves
     * @param  (callable(int): void)|null  $onProgress  told how many bytes each step wrote
     */
    public function add(string $name, $from, ?callable $onProgress = null): void
    {
        $at = $this->at;
        $time = time();
        $hash = hash_init('crc32b');
        $bytes = 0;

        // Its check and its length are only known afterwards, and put in then.
        $this->write(self::header($name, 0, 0, $time));

        if (is_string($from)) {
            hash_update($hash, $from);
            $this->write($from);
            $bytes = strlen($from);
        } else {
            while (! feof($from)) {
                $chunk = fread($from, self::CHUNK);

                if ($chunk === false) {
                    throw new RuntimeException('A file stopped being readable while the ZIP was made.');
                }

                hash_update($hash, $chunk);
                $this->write($chunk);
                $bytes += strlen($chunk);

                if ($onProgress !== null && $chunk !== '') {
                    $onProgress(strlen($chunk));
                }
            }
        }

        $crc = (int) hexdec(hash_final($hash));
        $end = $this->at;

        fseek($this->file, $at);
        $this->at = $at;
        $this->write(self::header($name, $crc, $bytes, $time));
        fseek($this->file, $end);
        $this->at = $end;

        $this->entries[] = ['name' => $name, 'crc' => $crc, 'bytes' => $bytes, 'at' => $at, 'time' => $time];
    }

    /** Takes back what was written of a file that could not be read to its end. */
    public function backTo(int $at): void
    {
        $at = max(0, $at);
        ftruncate($this->file, $at);
        fseek($this->file, $at);
        $this->at = $at;
    }

    /** The list of what is in it, without which it is not a ZIP. */
    public function finish(): void
    {
        $start = $this->at;

        foreach ($this->entries as $entry) {
            // Lengths and place always in the ZIP64 field: one shape for every size.
            $extra = pack('vvPPP', 0x0001, 24, $entry['bytes'], $entry['bytes'], $entry['at']);

            $this->write(pack('Vvvvv', 0x02014B50, 0x032D, 45, 0x0800, 0).pack('vv', ...self::dosTime($entry['time'])));
            $this->write(pack('VVVvvvvvVV', $entry['crc'], self::LARGE, self::LARGE, strlen($entry['name']), strlen($extra), 0, 0, 0, 0100644 << 16, self::LARGE).$entry['name'].$extra);
        }

        $length = $this->at - $start;
        $count = count($this->entries);
        $end64 = $this->at;

        $this->write(pack('VPvvVVPPPP', 0x06064B50, 44, 45, 45, 0, 0, $count, $count, $length, $start));
        $this->write(pack('VVPV', 0x07064B50, 0, $end64, 1));
        $this->write(pack('VvvvvVVv', 0x06054B50, 0, 0, min($count, 0xFFFF), min($count, 0xFFFF), min($length, self::LARGE), min($start, self::LARGE), 0));

        $this->close();
    }

    public function close(): void
    {
        if (is_resource($this->file)) {
            fclose($this->file);
        }
    }

    protected function write(string $bytes): void
    {
        if ($bytes !== '' && fwrite($this->file, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('The ZIP could not be written: the server\'s disk may be full.');
        }

        $this->at += strlen($bytes);
    }

    private static function header(string $name, int $crc, int $bytes, int $time): string
    {
        $extra = pack('vvPP', 0x0001, 16, $bytes, $bytes);

        return pack('Vvvv', 0x04034B50, 45, 0x0800, 0)
            .pack('vv', ...self::dosTime($time))
            .pack('VVVvv', $crc, self::LARGE, self::LARGE, strlen($name), strlen($extra))
            .$name.$extra;
    }

    private static function headerLength(string $name): int
    {
        return 30 + strlen($name) + 20;
    }

    /** @return array{0: int, 1: int} the time and the date as ZIP writes them */
    private static function dosTime(int $time): array
    {
        [$year, $month, $day, $hour, $minute, $second] = array_map(intval(...), explode(' ', date('Y n j G i s', $time)));

        return [($hour << 11) | ($minute << 5) | intdiv($second, 2), (max(0, $year - 1980) << 9) | ($month << 5) | $day];
    }
}
