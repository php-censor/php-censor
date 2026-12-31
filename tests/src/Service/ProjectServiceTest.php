<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Service;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model\Project;
use PHPCensor\Service\ProjectService;
use PHPCensor\Store\ProjectStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the ProjectService class.
 *
 * @author Dan Cryer <dan@block8.co.uk>
 *
 * @internal
 */
class ProjectServiceTest extends TestCase
{
    private ProjectService $testedService;
    private ProjectStore $projectStore;
    /**
     * @var ConfigurationInterface&Stub
     */
    private Stub $configuration;
    private DatabaseManager $databaseManager;
    private StoreRegistry $storeRegistry;

    #[Override]
    protected function setUp(): void
    {
        $this->configuration = $this->createStub(ConfigurationInterface::class);
        $this->databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$this->configuration])
            ->getStub()
        ;
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$this->databaseManager])
            ->getStub()
        ;

        $this->projectStore = $this
            ->getStubBuilder(ProjectStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getStub()
        ;

        $this->projectStore
            ->method('save')
            ->willReturnArgument(0)
        ;

        $this->testedService = new ProjectService($this->storeRegistry, $this->projectStore);
    }

    public function testExecuteCreateGithubProject(): void
    {
        $project = $this->testedService->createProject(
            'Test Project',
            'github',
            'php-censor/php-censor1',
            0
        );

        $this->assertSame('Test Project', $project->getTitle());
        $this->assertSame('github', $project->getType());
        $this->assertSame('php-censor/php-censor1', $project->getReference());
        $this->assertSame([], $project->getAccessInformation());

        $this->assertNull($project->getSshPrivateKey());
        $this->assertNull($project->getSshPublicKey());
        $this->assertNull($project->getBuildConfig());
        $this->assertNull($project->getDefaultBranch());
        $this->assertFalse($project->getArchived());
        $this->assertFalse($project->getDefaultBranchOnly());
        $this->assertTrue($project->getOverwriteBuildConfig());
        $this->assertFalse($project->getAllowPublicStatus());
        $this->assertSame(1, $project->getGroupId());
        $this->assertSame([], $project->getEnvironmentsNames());
    }

    #[DataProvider('provideExecuteCreateGithubProjectAccessInformationCases')]
    public function testExecuteCreateGithubProjectAccessInformation(string $reference, array $accessInformation): void
    {
        $project = $this->testedService->createProject(
            'Test Project',
            'github',
            $reference,
            0
        );

        $this->assertSame($accessInformation, $project->getAccessInformation());
    }

    public static function provideExecuteCreateGithubProjectAccessInformationCases(): iterable
    {
        return [
            [
                'git@github.com:php-censor/php-censor.git', [
                    'user' => 'git',
                    'domain' => 'github.com',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'git@github.com:php-censor/php-censor.git',
                ],
            ], [
                'git@sss.github.com:php-censor/php-censor.git', [
                    'user' => 'git',
                    'domain' => 'sss.github.com',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'git@sss.github.com:php-censor/php-censor.git',
                ],
            ], [
                'git@172.168.23.4:php-censor/php-censor.git', [
                    'user' => 'git',
                    'domain' => '172.168.23.4',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'git@172.168.23.4:php-censor/php-censor.git',
                ],
            ], [
                'ssh://git@github.com/php-censor/php-censor.git', [
                    'user' => 'git',
                    'domain' => 'github.com',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'ssh://git@github.com/php-censor/php-censor.git',
                ],
            ], [
                'ssh://git@172.168.23.4/php-censor/php-censor.git', [
                    'user' => 'git',
                    'domain' => '172.168.23.4',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'ssh://git@172.168.23.4/php-censor/php-censor.git',
                ],
            ], [
                'https://github.com/php-censor/php-censor.git', [
                    'domain' => 'github.com',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'https://github.com/php-censor/php-censor.git',
                ],
            ], [
                'https://172.168.23.4/php-censor/php-censor.git', [
                    'domain' => '172.168.23.4',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'https://172.168.23.4/php-censor/php-censor.git',
                ],
            ], [
                'http://github.com/php-censor/php-censor.git', [
                    'domain' => 'github.com',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'http://github.com/php-censor/php-censor.git',
                ],
            ], [
                'git@github.com:443/php-censor/php-censor.git', [
                    'user' => 'git',
                    'domain' => 'github.com',
                    'port' => '443',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'git@github.com:443/php-censor/php-censor.git',
                ],
            ], [
                'git@172.168.23.4:443/php-censor/php-censor.git', [
                    'user' => 'git',
                    'domain' => '172.168.23.4',
                    'port' => '443',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'git@172.168.23.4:443/php-censor/php-censor.git',
                ],
            ], [
                'ssh://git@github.com:443/php-censor/php-censor.git', [
                    'user' => 'git',
                    'domain' => 'github.com',
                    'port' => '443',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'ssh://git@github.com:443/php-censor/php-censor.git',
                ],
            ], [
                'ssh://git@172.168.23.4:443/php-censor/php-censor.git', [
                    'user' => 'git',
                    'domain' => '172.168.23.4',
                    'port' => '443',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'ssh://git@172.168.23.4:443/php-censor/php-censor.git',
                ],
            ], [
                'https://github.com:443/php-censor/php-censor.git', [
                    'domain' => 'github.com',
                    'port' => '443',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'https://github.com:443/php-censor/php-censor.git',
                ],
            ], [
                'https://172.168.23.4:443/php-censor/php-censor.git', [
                    'domain' => '172.168.23.4',
                    'port' => '443',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'https://172.168.23.4:443/php-censor/php-censor.git',
                ],
            ], [
                'http://github.com:443/php-censor/php-censor.git', [
                    'domain' => 'github.com',
                    'port' => '443',
                    'reference' => 'php-censor/php-censor',
                    'origin' => 'http://github.com:443/php-censor/php-censor.git',
                ],
            ], [
                'git@github:php-censor.git', [
                    'user' => 'git',
                    'domain' => 'github',
                    'reference' => 'php-censor',
                    'origin' => 'git@github:php-censor.git',
                ],
            ], [
                'ssh://git@github/php-censor.git', [
                    'user' => 'git',
                    'domain' => 'github',
                    'reference' => 'php-censor',
                    'origin' => 'ssh://git@github/php-censor.git',
                ],
            ], [
                'https://github/php-censor.git', [
                    'domain' => 'github',
                    'reference' => 'php-censor',
                    'origin' => 'https://github/php-censor.git',
                ],
            ], [
                'http://github/php-censor.git', [
                    'domain' => 'github',
                    'reference' => 'php-censor',
                    'origin' => 'http://github/php-censor.git',
                ],
            ], [
                'git@github:443/php-censor.git', [
                    'user' => 'git',
                    'domain' => 'github',
                    'port' => '443',
                    'reference' => 'php-censor',
                    'origin' => 'git@github:443/php-censor.git',
                ],
            ], [
                'ssh://git@github:443/php-censor.git', [
                    'user' => 'git',
                    'domain' => 'github',
                    'port' => '443',
                    'reference' => 'php-censor',
                    'origin' => 'ssh://git@github:443/php-censor.git',
                ],
            ], [
                'https://github:443/php-censor.git', [
                    'domain' => 'github',
                    'port' => '443',
                    'reference' => 'php-censor',
                    'origin' => 'https://github:443/php-censor.git',
                ],
            ], [
                'http://github:443/php-censor.git', [
                    'domain' => 'github',
                    'port' => '443',
                    'reference' => 'php-censor',
                    'origin' => 'http://github:443/php-censor.git',
                ],
            ],
        ];
    }

    public function testExecuteCreateProjectWithOptions(): void
    {
        $options = [
            'ssh_private_key' => 'private',
            'ssh_public_key' => 'public',
            'allow_public_status' => true,
            'overwrite_build_config' => false,
            'archived' => true,
            'default_branch_only' => true,
            'disable_parallel_builds' => true,
            'build_config' => 'config',
            'default_branch' => 'testbranch',
            'group' => 11,
            'environments' => 'env1',
        ];

        $returnValue = $this->testedService->createProject(
            'Test Project',
            'github',
            'vendor/project',
            0,
            $options
        );

        $this->assertSame('private', $returnValue->getSshPrivateKey());
        $this->assertSame('public', $returnValue->getSshPublicKey());
        $this->assertSame('config', $returnValue->getBuildConfig());
        $this->assertSame('testbranch', $returnValue->getDefaultBranch());
        $this->assertFalse($returnValue->getOverwriteBuildConfig());
        $this->assertTrue($returnValue->getArchived());
        $this->assertTrue($returnValue->getDefaultBranchOnly());
        $this->assertTrue($returnValue->getDisableParallelBuilds());
        $this->assertTrue($returnValue->getAllowPublicStatus());
        $this->assertSame(11, $returnValue->getGroupId());
        $this->assertSame([], $returnValue->getEnvironmentsNames());
    }

    public function testExecuteUpdateExistingProject(): void
    {
        $project = new Project($this->storeRegistry);
        $project->setTitle('Before Title');
        $project->setReference('Before Reference');
        $project->setType('github');

        $returnValue = $this->testedService->updateProject($project, 'After Title', 'bitbucket', 'After Reference');

        $this->assertSame('After Title', $returnValue->getTitle());
        $this->assertSame('After Reference', $returnValue->getReference());
        $this->assertSame('bitbucket', $returnValue->getType());
    }

    public function testExecuteUpdateProjectWithoutKeyOptionsKeepsTheKeys(): void
    {
        $project = new Project($this->storeRegistry);
        $project->setSshPrivateKey('private');
        $project->setSshPublicKey('public');

        // The project edit form omits both keys when its private key field is left blank.
        $returnValue = $this->testedService->updateProject($project, 'Test Project', 'github', 'vendor/project', [
            'build_config' => 'config',
        ]);

        $this->assertSame('private', $returnValue->getSshPrivateKey());
        $this->assertSame('public', $returnValue->getSshPublicKey());
    }

    public function testExecuteEmptyPublicStatus(): void
    {
        $project = new Project($this->storeRegistry);
        $project->setAllowPublicStatus(true);

        $options = [
            'ssh_private_key' => 'private',
            'ssh_public_key' => 'public',
            'build_config' => 'config',
        ];

        $returnValue = $this->testedService->updateProject($project, 'Test Project', 'github', 'vendor/project', $options);

        $this->assertFalse($returnValue->getAllowPublicStatus());
    }

    public function testExecuteDeleteProject(): void
    {
        $store = $this
            ->getMockBuilder(ProjectStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getMock()
        ;
        $store->expects($this->once())
            ->method('delete')
            ->willReturn(true)
        ;

        $service = new ProjectService($this->storeRegistry, $store);
        $project = new Project($this->storeRegistry);

        $this->assertFalse($service->deleteProject($project));

        $project->setId(1);
        $this->assertTrue($service->deleteProject($project));
    }
}
