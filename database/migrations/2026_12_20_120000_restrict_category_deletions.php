<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    /**
     * Protect both active and soft-deleted listings from category deletion.
     */
    public function up(): void
    {
        if (!\in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new \RuntimeException('Category foreign-key protection requires MySQL or MariaDB.');
        }

        foreach (['torrents', 'nzbs'] as $table) {
            $constraints = DB::select(
                'SELECT r.CONSTRAINT_NAME AS constraint_name, r.UPDATE_RULE AS update_rule, r.DELETE_RULE AS delete_rule
                 FROM information_schema.REFERENTIAL_CONSTRAINTS r
                 JOIN information_schema.KEY_COLUMN_USAGE k
                   ON k.CONSTRAINT_SCHEMA = r.CONSTRAINT_SCHEMA
                  AND k.TABLE_NAME = r.TABLE_NAME AND k.CONSTRAINT_NAME = r.CONSTRAINT_NAME
                 WHERE r.CONSTRAINT_SCHEMA = DATABASE() AND r.TABLE_NAME = ?
                   AND r.REFERENCED_TABLE_NAME = ? AND k.COLUMN_NAME = ?
                   AND k.REFERENCED_COLUMN_NAME = ?',
                [$table, 'categories', 'category_id', 'id']
            );

            if (\count($constraints) !== 1) {
                throw new \RuntimeException('Expected exactly one category foreign key on '.$table);
            }

            $constraint = $constraints[0];

            if (\in_array($constraint->delete_rule, ['RESTRICT', 'NO ACTION'], true)) {
                continue;
            }

            if ($constraint->delete_rule !== 'CASCADE'
                || !preg_match('/^[A-Za-z0-9_]+$/D', $constraint->constraint_name)
                || !\in_array($constraint->update_rule, ['CASCADE', 'RESTRICT', 'NO ACTION'], true)) {
                throw new \RuntimeException('Unexpected category foreign key on '.$table);
            }

            // Do not disable foreign-key checks: the replacement validates
            // existing records and preserves the previous update semantics.
            DB::statement(sprintf(
                'ALTER TABLE `%s` DROP FOREIGN KEY `%s`, ADD CONSTRAINT `fk_%s_category_restrict` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE RESTRICT ON UPDATE %s',
                $table, $constraint->constraint_name, $table, $constraint->update_rule
            ));
        }
    }

    public function down(): void
    {
        // Deliberately irreversible: do not restore a destructive cascade.
    }
};
