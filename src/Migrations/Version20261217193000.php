<?php

declare(strict_types=1);

namespace InSquare\OpendxpSitemapBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217193000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store image URL lists for object sitemap entries.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if (!$this->hasImageUrlsColumn()) {
            $this->addSql('ALTER TABLE sitemap_item ADD image_urls JSON DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if ($this->hasImageUrlsColumn()) {
            $this->addSql('ALTER TABLE sitemap_item DROP COLUMN image_urls');
        }
    }

    private function hasImageUrlsColumn(): bool
    {
        $platform = $this->connection->getDatabasePlatform()->getName();
        $this->abortIf(
            !in_array($platform, ['mysql', 'mariadb'], true),
            'This sitemap migration requires MySQL or MariaDB.'
        );

        return isset($this->connection->createSchemaManager()->listTableColumns('sitemap_item')['image_urls']);
    }
}
