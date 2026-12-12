<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class UserIdentitiesNewTable extends AbstractMigration
{
    public function up(): void
    {
        $identities = $this->table('user_identities');

        // Issuer and subject are case-sensitive: compare them byte by byte on MySQL.
        $binaryOptions = [];
        if ('mysql' === $this->getAdapter()->getAdapterType()) {
            $binaryOptions['collation'] = 'utf8mb4_bin';
        }

        /**
         * The issuer is limited to 255 characters: keeps the (issuer, subject) unique key well under MySQL's
         * 3072-byte index limit.
         *
         * Phinx's addColumn() array shape omits "collation", which Column::setOptions() does support.
         *
         * @psalm-suppress InvalidArgument
         */
        $identities
            ->addColumn('user_id', 'integer')
            ->addColumn('issuer', 'string', \array_merge(['limit' => 255], $binaryOptions))
            ->addColumn('subject', 'string', \array_merge(['limit' => 255], $binaryOptions))
            ->addColumn('create_date', 'datetime')
            ->addColumn('last_login_date', 'datetime', ['null' => true])

            ->addIndex(['issuer', 'subject'], ['unique' => true])
            ->addIndex(['user_id'])

            ->save()
        ;

        $identities
            ->addForeignKey(
                'user_id',
                'users',
                'id',
                ['delete' => 'CASCADE', 'update' => 'CASCADE']
            )
            ->save()
        ;
    }

    public function down(): void
    {
        $identities = $this->table('user_identities');

        $identities
            ->drop()
            ->save()
        ;
    }
}
