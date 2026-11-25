<?php

namespace App\Services\Elkopro;

use RuntimeException;

class PartnerFtp
{
    private $connection;

    public function __construct()
    {
        $host = config('elkopro.ftp_host');
        $user = config('elkopro.ftp_user');
        $password = config('elkopro.ftp_password');
        if (!$host || !$user || !$password) {
            throw new RuntimeException('Заполните настройки FTP ЭлкоПро');
        }
        $this->connection = ftp_connect($host, 21, 30);
        if (!$this->connection || !ftp_login($this->connection, $user, $password)
            || !ftp_pasv($this->connection, true)) {
            throw new RuntimeException('Не удалось подключиться к FTP ЭлкоПро');
        }
    }

    public function download(string $path): void
    {
        if (!ftp_get($this->connection, $path, PartnerWorkbook::NAME, FTP_BINARY)) {
            throw new RuntimeException('Не удалось скачать прайс партнёра');
        }
    }

    public function publish(string $path, string $originalHash): void
    {
        $temp = '.elkopro-' . bin2hex(random_bytes(8)) . '.tmp';
        $scratch = tmpfile();
        try {
            if (!ftp_put($this->connection, $temp, $path, FTP_BINARY)
                || $this->remoteHash($temp, $scratch) !== hash_file('sha256', $path)) {
                throw new RuntimeException('Ошибка проверки загруженного прайса');
            }
            if ($this->remoteHash(PartnerWorkbook::NAME, $scratch) !== $originalHash) {
                throw new RuntimeException('Прайс на FTP изменился во время расчёта');
            }
            if (!ftp_rename($this->connection, $temp, PartnerWorkbook::NAME)) {
                throw new RuntimeException('FTP не выполнил замену рабочего файла');
            }
            $temp = null;
        } finally {
            fclose($scratch);
            if ($temp !== null) {
                @ftp_delete($this->connection, $temp);
            }
        }
    }

    private function remoteHash(string $name, $scratch): string
    {
        rewind($scratch);
        ftruncate($scratch, 0);
        if (!ftp_fget($this->connection, $scratch, $name, FTP_BINARY)) {
            throw new RuntimeException('Не удалось сверить файл на FTP');
        }
        rewind($scratch);
        $ctx = hash_init('sha256');
        hash_update_stream($ctx, $scratch);
        return hash_final($ctx);
    }

    public function __destruct()
    {
        if ($this->connection) {
            ftp_close($this->connection);
        }
    }
}
