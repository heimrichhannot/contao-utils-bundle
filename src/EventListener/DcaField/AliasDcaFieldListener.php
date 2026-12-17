<?php

namespace HeimrichHannot\UtilsBundle\EventListener\DcaField;

use Contao\Controller;
use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Slug\Slug;
use Contao\DataContainer;
use Contao\FrontendUser;
use Contao\MemberModel;
use Doctrine\DBAL\Connection;
use HeimrichHannot\UtilsBundle\Dca\AliasField;
use HeimrichHannot\UtilsBundle\Dca\AliasFieldConfiguration;

class AliasDcaFieldListener extends AbstractDcaFieldListener
{
    #[AsHook('loadDataContainer')]
    public function onLoadDataContainer(string $table): void
    {
        if (!isset(AliasField::getRegistrations()[$table])) {
            return;
        }

        /** @var AliasFieldConfiguration $registration */
        $registration = AliasField::getRegistrations()[$table];

        $field = AliasField::getField();
        if (is_array($registration->generateAliasCallback)) {
            $field['save_callback'][] = $registration->generateAliasCallback;
        }

        $this->applyDefaultFieldAdjustments($field, $registration);

        $GLOBALS['TL_DCA'][$table]['fields'][$registration->fieldName] = $field;
    }

    #[AsHook('createNewUser', priority: 100)]
    public function onCreateNewUser(int|string $id): void
    {
        $framework = $this->container->get('contao.framework');
        $framework->getAdapter(Controller::class)->loadDataContainer('tl_member');

        /** @var AliasFieldConfiguration|null $config */
        $config = AliasField::getRegistrations()['tl_member'] ?? null;
        if (null === $config?->createNewUserCondition) {
            return;
        }

        $member = $framework->getAdapter(MemberModel::class)->findByPk($id);
        if (!$member || '' !== (string) $member->{$config->fieldName} || !($config->createNewUserCondition)($member)) {
            return;
        }

        $alias = $this->generateAlias($config, $member->row(), $id);
        if ('' === $alias) {
            return;
        }

        // An earlier hook may have written an alias directly, bypassing Contao's model registry.
        $connection = $this->container->get(Connection::class);
        $field = $connection->getDatabasePlatform()->quoteSingleIdentifier($config->fieldName);
        if (!$connection->executeStatement(
            "UPDATE tl_member SET $field = ? WHERE id = ? AND ($field = '' OR $field IS NULL)",
            [$alias, $id]
        )) {
            $alias = $connection->fetchOne("SELECT $field FROM tl_member WHERE id = ?", [$id]);
        }

        if (false !== $alias) {
            $member->mergeRow([$config->fieldName => $alias]);
        }
    }

    public function onFieldsAliasSaveCallback($value, DataContainer|FrontendUser|null $dc)
    {
        if (preg_match('/^[1-9]\d*$/', (string) $value)) {
            throw new \Exception(sprintf($GLOBALS['TL_LANG']['ERR']['aliasNumeric'], $value));
        }

        // Both frontend modules validate uniqueness themselves. Registration passes
        // null and defers generation to createNewUser, personal data passes the user.
        if (!$dc instanceof DataContainer) {
            return $value;
        }

        /** @var AliasFieldConfiguration $config */
        $config = AliasField::getRegistrations()[$dc->table] ?? new AliasFieldConfiguration($dc->table);

        if (!$value) {
            return $this->generateAlias($config, $dc->getCurrentRecord() ?? [], $dc->id);
        }

        if ($this->aliasExists($config, $value, $dc->id)) {
            throw new \Exception(sprintf($GLOBALS['TL_LANG']['ERR']['aliasExists'], $value));
        }

        return $value;
    }

    private function generateAlias(AliasFieldConfiguration $config, array $row, int|string|null $id): string
    {
        $title = (string) ($row[$config->titleField] ?? '');
        $slug = $this->container->get('contao.slug');
        $options = isset($row['pid']) ? (int) $row['pid'] : [];
        $exists = fn (string $alias): bool => $this->aliasExists($config, $alias, $id);

        if ('tl_member' !== $config->getTable() || null === $config->createNewUserCondition) {
            return $slug->generate($title, $options, $exists);
        }

        if ('' === trim($title)) {
            return '';
        }

        $base = $slug->generate($title, $options);
        if ('' === $base) {
            $base = 'member-'.$id;
        }

        // Contao appends suffixes after slug generation. Reserve their space before checking each candidate.
        $limit = (int) ($config->getEvalValue('maxlength') ?? AliasField::getField()['eval']['maxlength']);
        for ($count = 1; ; ++$count) {
            $suffix = 1 === $count ? '' : '-'.$count;
            $length = $limit - strlen($suffix);
            if ($length < 1) {
                return '';
            }

            $alias = rtrim(mb_substr((string) $base, 0, $length), '-').$suffix;
            if (!preg_match('/^[1-9]\d*$/', $alias) && !$exists($alias)) {
                return $alias;
            }
        }
    }

    private function aliasExists(AliasFieldConfiguration $config, string $alias, int|string|null $id): bool
    {
        $connection = $this->container->get(Connection::class);
        $platform = $connection->getDatabasePlatform();
        $table = $platform->quoteSingleIdentifier($config->getTable());
        $field = $platform->quoteSingleIdentifier($config->fieldName);

        return false !== $connection->fetchOne("SELECT id FROM $table WHERE $field = ? AND id != ?", [$alias, $id ?? 0]);
    }

    public static function getSubscribedServices(): array
    {
        return array_merge(
            [
                Connection::class,
                'contao.slug' => Slug::class,
                'contao.framework' => ContaoFramework::class,
            ],
            parent::getSubscribedServices()
        );
    }
}