<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class ProjectDisableParallelBuilds extends AbstractMigration
{
    public function up(): void
    {
        $projects = $this->table('projects');

        $projects
            ->addColumn('disable_parallel_builds', 'integer', ['default' => 0])

            ->save()
        ;
    }

    public function down(): void
    {
        $projects = $this->table('projects');

        $projects
            ->removeColumn('disable_parallel_builds')

            ->save()
        ;
    }
}
