<?php

/*
 * Copyright (c) 2022 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\UtilsBundle\Tests;

use Contao\ContentModel;
use Contao\Controller;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\InsertTag\InsertTagParser;
use Contao\CoreBundle\Routing\Content\PageResolver;
use Contao\CoreBundle\Routing\Content\StringResolver;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\CoreBundle\Routing\Page\PageRegistry;
use Contao\CoreBundle\Routing\PageUrlGenerator;
use Contao\Model;
use Contao\Model\Collection;
use Contao\PageModel;
use Contao\TestCase\ContaoTestCase;
use Contao\UserModel;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Cmf\Component\Routing\RouteProviderInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\UrlHelper;
use Symfony\Component\Routing\RequestContext;

abstract class AbstractUtilsTestCase extends ContaoTestCase
{
    use ModelMockTrait;

    abstract public function getTestInstance(array $parameters = [], ?MockBuilder $mockBuilder = null);

    /**
     * A content URL generator with the real Contao page routing and resolvers.
     * Only the insert tag parser is stubbed and returns its input unchanged.
     */
    protected function createContentUrlGenerator(): ContentUrlGenerator
    {
        $pageRegistry = new PageRegistry($this->createMock(Connection::class));
        $insertTagParser = $this->createMock(InsertTagParser::class);
        $insertTagParser->method('replaceInline')->willReturnArgument(0);
        $requestStack = new RequestStack();
        $requestContext = new RequestContext();

        return new ContentUrlGenerator(
            new PageUrlGenerator($this->createMock(RouteProviderInterface::class), $pageRegistry),
            $pageRegistry,
            $this->createMock(EntityManagerInterface::class),
            [
                new PageResolver($this->mockContaoFramework([
                    PageModel::class => $this->mockAdapter(['findById', 'findFirstPublishedRegularByPid']),
                ])),
                new StringResolver($insertTagParser, new UrlHelper($requestStack, $requestContext), $requestStack, $requestContext),
            ],
        );
    }

    protected function mockPageModel(array $properties): PageModel
    {
        return $this->mockClassWithProperties(PageModel::class, [
            'type' => 'regular',
            'domain' => 'example.org',
            'rootUseSSL' => true,
            'rootLanguage' => 'de',
            'urlPrefix' => '',
            'urlSuffix' => '.html',
            ...$properties,
        ], ['getPk', 'getTable']);
    }

    /**
     * @return Adapter|MockObject|Model
     */
    protected function mockModelAdapter()
    {
        $adapter = $this->mockAdapter(['getClassFromTable']);
        $adapter->method('getClassFromTable')->willReturnCallback(function ($strTable) {
            switch ($strTable) {
               case 'tl_content':
                   return ContentModel::class;

                case 'tl_page':
                    return PageModel::class;

               case 'tl_user':
                   return UserModel::class;

               case 'null':
               default:
                   return null;
           }
        });

        return $adapter;
    }

    /**
     * @return Adapter|MockObject|ContentModel
     */
    protected function mockContentModelAdapter()
    {
        $contentModelId5 = $this->mockModelObject(ContentModel::class, [
            'id' => 5,
            'pid' => 3,
            'alias' => 'number-5',
        ]);
        $contentModelId7 = $this->mockModelObject(ContentModel::class, [
            'id' => 7,
            'pid' => 3,
            'alias' => 'seven',
        ]);

        $contentAdapter = $this->mockAdapter(['findBy', 'findByPk', 'findOneBy', 'findByIdOrAlias']);

        $contentAdapter->method('findBy')->willReturnCallback(
            function ($columns, $values, $options) use ($contentModelId5, $contentModelId7) {
                $ids = [];

                if (null === $columns) {
                    return new Collection([$contentModelId5, $contentModelId7], 'tl_content');
                }

                if ('id=?' === $columns[0] && 5 === (int) $values[0]) {
                    return $contentModelId5;
                }

                if ('pid=?' === $columns[0] && 3 === (int) $values[0]) {
                    return new Collection([$contentModelId5, $contentModelId7], 'tl_content');
                }

                if ('tl_content.id IN(' === substr($columns[0], 0, \strlen('tl_content.id IN('))) {
                    $ids = substr($columns[0], \strlen('tl_content.id IN('), -1);
                    $ids = explode(',', $ids);
                }

                $collection = [];

                if (!empty($ids)) {
                    if (\in_array(5, $ids)) {
                        $collection[] = $contentModelId5;
                    }

                    if (\in_array(7, $ids)) {
                        $collection[] = $contentModelId7;
                    }
                }

                if (!empty($collection)) {
                    return new Collection($collection, 'tl_content');
                }

                return null;
            }
        );

        $contentAdapter->method('findByPk')->willReturnCallback(
            function ($varValue, array $arrOptions = []) use ($contentModelId5, $contentModelId7) {
                switch ($varValue) {
                    case 5:
                        return $contentModelId5;

                    case 7:
                        return $contentModelId7;
                }

                return null;
            }
        );

        $contentAdapter->method('findOneBy')->willReturnCallback(
            function ($varValue, array $arrOptions = []) use ($contentModelId5, $contentModelId7) {
                switch ($varValue) {
                    case 5:
                        return $contentModelId5;

                    case 7:
                        return $contentModelId7;
                }

                return $contentModelId5;
            }
        );

        $contentAdapter->method('findByIdOrAlias')->willReturnCallback(
            function ($varValue, array $arrOptions = []) use ($contentModelId5, $contentModelId7) {
                switch ($varValue) {
                    case 5:
                    case $contentModelId5->alias:
                        return $contentModelId5;

                    case 7:
                    case $contentModelId7->alias:
                        return $contentModelId7;
                }

                return $contentModelId5;
            }
        );

        return $contentAdapter;
    }

    /**
     * @return Adapter|MockObject|Controller
     */
    protected function mockControllerAdapter()
    {
        $adapter = $this->mockAdapter(['replaceInsertTags']);
        $adapter->method('replaceInsertTags')->willReturnCallback(function ($strBuffer, $blnCache = true) {
            return $strBuffer;
        });

        return $adapter;
    }

    protected function getFixturesPath(): string
    {
        return __DIR__.'/Fixtures';
    }

    protected function createModelDummyInstance(string $table, array $data = []): Model
    {
        return new class($table, $data) extends Model {

            protected static $strTable;
            protected $blnPreventSaving = true;

            public function __construct(string $table, array $data = [])
            {
                $this->strTable = $table;
                $this->setRow($data);
            }

            public function __set($strKey, $varValue)
            {
                if (isset($this->arrData[$strKey]) && $this->arrData[$strKey] === $varValue)
                {
                    return;
                }

                $this->arrData[$strKey] = $varValue;
            }

            public function setRow(array $arrData)
            {
                foreach ($arrData as $k => $v)
                {
                    if (static::isJoinedField($k))
                    {
                        unset($arrData[$k]);
                    }
                }

                $this->arrData = $arrData;

                return $this;
            }
        };
    }
}
