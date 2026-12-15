<?php

use PHPUnit\Framework\TestCase;

final class DbFetchOneTest extends TestCase
{
    public function testAnotherConnectionCanWriteWhileTheRowIsKept(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lock');
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 1];
        $reader = new PDO('sqlite:' . $file, null, null, $options);
        $writer = new PDO('sqlite:' . $file, null, null, $options);
        $reader->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v INTEGER)');
        $reader->exec('INSERT INTO t VALUES (1, 0)');
        $previous = $GLOBALS['db_pdo_override'] ?? null;
        $GLOBALS['db_pdo_override'] = $reader;
        try {
            $row = db_fetch_one('SELECT * FROM t WHERE id = ?', [1]);
            $this->assertSame(0, (int) $row['v']);
            $this->assertSame(1, $writer->exec('UPDATE t SET v = 1'));
        } finally {
            $GLOBALS['db_pdo_override'] = $previous;
            unset($reader, $writer);
            unlink($file);
        }
    }
}
