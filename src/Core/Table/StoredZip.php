<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** @internal a ZIP archive of stored (uncompressed) entries, for XLSX exports */
final class StoredZip
{
    private string $out = '';

    private string $central = '';

    private int $entries = 0;

    public function file(string $name, string $data): void
    {
        $offset = strlen($this->out);
        $crc = (int) hexdec(hash('crc32b', $data));
        $size = strlen($data);
        // 1980-01-01 00:00, the earliest DOS time: the file carries no clock. Bit 11: UTF-8 names.
        $this->out .= pack('VvvvvvVVVvv', 0x04034B50, 20, 0x0800, 0, 0, 0x21, $crc, $size, $size, strlen($name), 0).$name.$data;
        $this->central .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 20, 20, 0x0800, 0, 0, 0x21, $crc, $size, $size, strlen($name), 0, 0, 0, 0, 0, $offset).$name;
        $this->entries++;
    }

    public function finish(): string
    {
        return $this->out.$this->central.pack('VvvvvVVv', 0x06054B50, 0, 0, $this->entries, $this->entries, strlen($this->central), strlen($this->out), 0);
    }
}
