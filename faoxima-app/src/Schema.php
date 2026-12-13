<?php
declare(strict_types=1);

namespace Faoxima;

/** Applies sql/schema.sql (idempotent: CREATE TABLE IF NOT EXISTS). */
final class Schema
{
    public static function apply(Db $db): int
    {
        $sql = (string)file_get_contents(FX_APP_DIR . '/sql/schema.sql');
        $sql = (string)preg_replace('/^--.*$/m', '', $sql);
        $count = 0;
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $db->pdo()->exec($statement);
            $count++;
        }
        return $count;
    }
}
