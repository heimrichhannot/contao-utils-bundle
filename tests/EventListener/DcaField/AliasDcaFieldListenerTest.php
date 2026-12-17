<?php

namespace EventListener\DcaField;

use Ausi\SlugGenerator\SlugGenerator;
use Contao\Controller;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Slug\Slug;
use Contao\Database;
use Contao\DataContainer;
use Contao\FrontendUser;
use Contao\MemberModel;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use HeimrichHannot\UtilsBundle\Dca\AliasField;
use HeimrichHannot\UtilsBundle\EventListener\DcaField\AliasDcaFieldListener;
use HeimrichHannot\UtilsBundle\Tests\AbstractUtilsTestCase;
use PHPUnit\Framework\MockObject\MockBuilder;
use Psr\Container\ContainerInterface;

class AliasDcaFieldListenerTest extends AbstractUtilsTestCase
{

    private Connection $connection;

    public function getTestInstance(array $parameters = [], ?MockBuilder $mockBuilder = null)
    {
        $container = $parameters['container'] ?? $this->createMock(ContainerInterface::class);

        return new AliasDcaFieldListener($container);
    }

    public function testOnLoadDataContainer()
    {
        $GLOBALS['TL_DCA']['tl_test'] = [];

        $instance = $this->getTestInstance();
        $instance->onLoadDataContainer('tl_test');
        $this->assertEmpty($GLOBALS['TL_DCA']['tl_test']);

        AliasField::register('tl_test');
        $instance->onLoadDataContainer('tl_test');
        $this->assertArrayHasKey('fields', $GLOBALS['TL_DCA']['tl_test']);
        $this->assertArrayHasKey('alias', $GLOBALS['TL_DCA']['tl_test']['fields']);
        $this->assertSame(
            [AliasDcaFieldListener::class, 'onFieldsAliasSaveCallback'],
            $GLOBALS['TL_DCA']['tl_test']['fields']['alias']['save_callback'][0]
        );

        AliasField::register('tl_test')->setGenerateAliasCallback(null);
        $instance->onLoadDataContainer('tl_test');
        $this->assertArrayHasKey('fields', $GLOBALS['TL_DCA']['tl_test']);
        $this->assertArrayHasKey('alias', $GLOBALS['TL_DCA']['tl_test']['fields']);
        $this->assertEmpty(
            $GLOBALS['TL_DCA']['tl_test']['fields']['alias']['save_callback']
        );
    }

    public function testCustomTitleField()
    {
        $slug = $this->createMock(Slug::class);
        $slug->expects($this->once())
            ->method('generate')
            ->willReturnCallback(function ($value) {
                return (new SlugGenerator())->generate($value);
            });

        $framework = $this->createMock(ContaoFramework::class);

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(function (string $id) use ($slug, $framework) {
            switch ($id) {
                case 'contao.slug':
                case Slug::class:
                    return $slug;
                case 'contao.framework':
                    return $framework;
                default:
                    throw new \InvalidArgumentException("Unknown service: $id");
            }
        });

        $listener = $this->getTestInstance([
            'container' => $container,
        ]);

        AliasField::register('tl_test')
            ->setTitleField('name');
        $this->assertSame(
            'test-name', $listener->onFieldsAliasSaveCallback(
            '',
            $this->createDataContainerMock(['table' => 'tl_test', 'id' => 1, 'name' => 'Test Name', 'pid' => 1])
        )
        );
    }

    public function testCustomFieldName()
    {
        $instance = $this->getTestInstance();
        AliasField::register('tl_test')
            ->setFieldName('customAlias');
        $instance->onLoadDataContainer('tl_test');
        $this->assertArrayHasKey('fields', $GLOBALS['TL_DCA']['tl_test']);
        $this->assertArrayHasKey('customAlias', $GLOBALS['TL_DCA']['tl_test']['fields']);
        $this->assertSame(
            [AliasDcaFieldListener::class, 'onFieldsAliasSaveCallback'],
            $GLOBALS['TL_DCA']['tl_test']['fields']['customAlias']['save_callback'][0]
        );
    }

    public function testOnFieldsAliasSaveCallbackGeneratesAliasIfEmpty()
    {
        $slug = $this->createMock(Slug::class);
        $slug->expects($this->once())
            ->method('generate')
            ->willReturn('generated-alias');

        $framework = $this->createMock(ContaoFramework::class);

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(function (string $id) use ($slug, $framework) {
            switch ($id) {
                case 'contao.slug':
                case Slug::class:
                    return $slug;
                case 'contao.framework':
                    return $framework;
                default:
                    throw new \InvalidArgumentException("Unknown service: $id");
            }
        });

        $listener = $this->getTestInstance([
            'container' => $container,
        ]);

        $dc = $this->createDataContainerMock(['table' => 'tl_article', 'id' => 1, 'title' => 'Test', 'pid' => 1]);
        $result = $listener->onFieldsAliasSaveCallback('', $dc);
        $this->assertEquals('generated-alias', $result);
    }

    public function testOnFieldsAliasSaveCallbackThrowsOnNumericAlias()
    {
        $this->expectException(\Exception::class);

        $slug = $this->createMock(Slug::class);
        $framework = $this->mockContaoFramework();
        $framework->method('createInstance')->willReturn($this->createMock(Database::class));

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(function (string $id) use ($slug, $framework) {
            switch ($id) {
                case 'contao.slug':
                case Slug::class:
                    return $slug;
                case 'contao.framework':
                    return $framework;
                default:
                    throw new \InvalidArgumentException("Unknown service: $id");
            }
        });


        $listener = $this->getTestInstance([
            'container' => $container,
        ]);

        $dc = $this->createDataContainerMock(['table' => 'tl_article', 'id' => 1, 'title' => 'Test', 'pid' => 1]);
        $GLOBALS['TL_LANG']['ERR']['aliasNumeric'] = 'Alias darf nicht numerisch sein: %s';

        $listener->onFieldsAliasSaveCallback('123', $dc);
    }

    public function testOnFieldsAliasSaveCallbackThrowsOnExistingAlias(): void
    {
        AliasField::register('tl_member');
        $listener = $this->createMemberListener();
        $GLOBALS['TL_LANG']['ERR']['aliasExists'] = 'Duplicate alias: %s';
        $dc = $this->createDataContainerMock(['table' => 'tl_member', 'id' => 2]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Duplicate alias: taken');
        $listener->onFieldsAliasSaveCallback('taken', $dc);
    }

    public function testRegistrationFormPassesNoDataContainer(): void
    {
        $listener = $this->getTestInstance();
        $this->assertSame('', $listener->onFieldsAliasSaveCallback('', null));
        $this->assertSame('chosen', $listener->onFieldsAliasSaveCallback('chosen', null));

        $GLOBALS['TL_LANG']['ERR']['aliasNumeric'] = 'Numeric alias: %s';
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Numeric alias: 123');
        $listener->onFieldsAliasSaveCallback('123', null);
    }

    public function testPersonalDataFormPassesTheFrontendUser(): void
    {
        $listener = $this->getTestInstance();
        $user = $this->createMock(FrontendUser::class);
        $this->assertSame('chosen', $listener->onFieldsAliasSaveCallback('chosen', $user));
    }

    public function testRegistrationIsOptIn(): void
    {
        AliasField::register('tl_member')->setTitleField('company');
        AliasField::register('tl_other')->generateOnCreateNewUser();
        $this->createMemberListener()->onCreateNewUser(2);
    }

    public function testRegistrationKeepsAnExistingAlias(): void
    {
        AliasField::register('tl_member')->setTitleField('company')->generateOnCreateNewUser();
        $member = $this->mockModelObject(MemberModel::class, ['id' => 2, 'company' => 'Company', 'alias' => 'keep-me']);
        $member->expects($this->never())->method('save');
        $this->createMemberListener($member)->onCreateNewUser(2);
        $this->assertSame('keep-me', $member->alias);
    }

    public function testRegistrationPreservesAnAliasWrittenOutsideTheModelRegistry(): void
    {
        AliasField::register('tl_member')->setTitleField('company')->generateOnCreateNewUser();
        $member = $this->mockModelObject(MemberModel::class, ['id' => 2, 'company' => 'Company', 'alias' => '']);
        $listener = $this->createMemberListener($member);
        $this->connection->executeStatement("UPDATE tl_member SET alias = 'already-set' WHERE id = 2");

        $listener->onCreateNewUser(2);
        $this->assertSame('already-set', $this->connection->fetchOne('SELECT alias FROM tl_member WHERE id = 2'));
        $this->assertSame('already-set', $member->alias);
    }

    public function testRegistrationUsesConfiguredFieldsAndPreservesTheAlias(): void
    {
        AliasField::register('tl_member')
            ->setTitleField('company')
            ->setFieldName('profileAlias')
            ->generateOnCreateNewUser();

        $member = $this->mockModelObject(MemberModel::class, [
            'id' => 2, 'company' => 'Test & Company', 'alias' => 'original', 'disable' => true,
        ]);
        $listener = $this->createMemberListener($member);
        $listener->onCreateNewUser('2');
        $listener->onCreateNewUser(2);

        $this->assertSame('test-company-2', $member->profileAlias);
        $this->assertSame('test-company-2', $this->connection->fetchOne('SELECT profileAlias FROM tl_member WHERE id = 2'));
        $this->assertSame('original', $member->alias);
        $this->assertTrue($member->disable);
        $this->assertSame(1, (int) $this->connection->fetchOne('SELECT disable FROM tl_member WHERE id = 2'));

        $dc = $this->createDataContainerMock(['table' => 'tl_member', 'id' => 2, 'company' => $member->company]);
        $this->assertSame($member->profileAlias, $listener->onFieldsAliasSaveCallback('', $dc));
        $ownRecord = $this->createDataContainerMock(['table' => 'tl_member', 'id' => 1]);
        $this->assertSame('test-company', $listener->onFieldsAliasSaveCallback('test-company', $ownRecord));
    }

    public function testRegistrationSkipsExcludedMembersAndBlankTitles(): void
    {
        AliasField::register('tl_member')->setTitleField('company')
            ->generateOnCreateNewUser(static fn (MemberModel $member): bool => $member->login);
        $member = $this->mockModelObject(MemberModel::class, ['id' => 2, 'company' => 'Company', 'login' => false]);
        $member->expects($this->never())->method('save');
        $listener = $this->createMemberListener($member);
        $listener->onCreateNewUser(2);
        $member->login = true;
        $member->company = '  ';
        $listener->onCreateNewUser(2);
        $this->assertNull($member->alias);
        $this->assertSame('', $this->connection->fetchOne('SELECT alias FROM tl_member WHERE id = 2'));
    }

    public function testRegistrationUsesContaoSlugsAndKeepsSuffixWithinLimit(): void
    {
        AliasField::register('tl_member')->setTitleField('company')
            ->generateOnCreateNewUser(static fn (MemberModel $member): bool => $member->login)
            ->setEvalValue('maxlength', 12);

        foreach (['123' => 'id-123', '+++' => 'member-2', 'Long Company Name' => 'long-compa-2'] as $title => $expected) {
            $member = $this->mockModelObject(MemberModel::class, ['id' => 2, 'company' => $title, 'login' => true]);
            $this->createMemberListener($member)->onCreateNewUser(2);
            $this->assertSame($expected, $member->alias);
            $this->assertSame($expected, $this->connection->fetchOne('SELECT alias FROM tl_member WHERE id = 2'));
        }
    }

    private function createMemberListener(?MemberModel $member = null): AliasDcaFieldListener
    {
        $member?->method('mergeRow')->willReturnCallback(static function (array $row) use ($member) {
            foreach ($row as $key => $value) {
                $member->$key = $value;
            }

            return $member;
        });
        $controller = $this->mockAdapter(['loadDataContainer']);
        $controller->method('loadDataContainer')->with('tl_member');
        $members = $this->mockAdapter(['findByPk']);
        $members->expects($member ? $this->atLeastOnce() : $this->never())->method('findByPk')->with(2)->willReturn($member);

        $container = $this->getContainerWithContaoConfiguration();
        $container->set('contao.framework', $this->mockContaoFramework([
            Controller::class => $controller,
            MemberModel::class => $members,
        ]));
        $configuration = new Configuration();
        $configuration->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $connection->executeStatement('CREATE TABLE tl_member (id INTEGER PRIMARY KEY, alias TEXT, profileAlias TEXT, disable INTEGER)');
        $connection->insert('tl_member', ['id' => 1, 'alias' => 'taken', 'profileAlias' => 'test-company']);
        $connection->insert('tl_member', ['id' => 2, 'alias' => '', 'disable' => 1]);
        $connection->insert('tl_member', ['id' => 3, 'alias' => 'long-company']);
        $this->connection = $connection;
        $container->set(Connection::class, $connection);

        return new AliasDcaFieldListener($container);
    }

    private function createDataContainerMock(array $row): DataContainer
    {
        return new class ($row) extends DataContainer {
            public int $id;
            public string $table;

            public function __construct(array $row)
            {
                $this->table = $row['table'];
                $this->strTable = $row['table'];
                $this->id = $row['id'];
                $this->intId = $row['id'];

                static::setCurrentRecordCache($this->id, $this->table, $row);
            }

            public function __get($strKey)
            {
                if (isset($this->{$strKey})) {
                    return $this->{$strKey};
                }

                return parent::__get($strKey);
            }

            public function __set($strKey, $varValue)
            {
                if (isset($this->{$strKey})) {
                    $this->{$strKey} = $varValue;
                } else {
                    parent::__set($strKey, $varValue);
                }
            }

            public function getPalette()
            {
                // TODO: Implement getPalette() method.
            }

            protected function save($varValue)
            {
                // TODO: Implement save() method.
            }

            protected static function preloadCurrentRecords(array $ids, string $table): void {}

            protected function denyAccessUnlessGranted($attribute, $subject): void
            {
                return;
            }


        };
    }

}