<?php

namespace InSquare\OpendxpSitemapBundle\Tests\Dumper;

use Doctrine\DBAL\DriverManager;
use InSquare\OpendxpSitemapBundle\Dumper\SitemapDumper;
use InSquare\OpendxpSitemapBundle\Generator\ObjectGeneratorInterface;
use InSquare\OpendxpSitemapBundle\Generator\SitemapItemData;
use InSquare\OpendxpSitemapBundle\Message\SitemapItemCreateMessage;
use InSquare\OpendxpSitemapBundle\Registry\ObjectGeneratorRegistry;
use InSquare\OpendxpSitemapBundle\Repository\SitemapItemRepository;
use PHPUnit\Framework\TestCase;

final class SitemapDumperTest extends TestCase
{
    private const OBJECT_CLASS = 'InSquare\\OpendxpSitemapBundle\\Tests\\Fixture\\Post';
    private const OBJECT_GENERATOR_CLASS = 'InSquare\\OpendxpSitemapBundle\\Tests\\Fixture\\PostGenerator';

    private string $outputDir;

    protected function setUp(): void
    {
        $this->outputDir = sys_get_temp_dir() . '/opendxp_sitemap_test_' . bin2hex(random_bytes(6)) . '/public/sitemap';
    }

    protected function tearDown(): void
    {
        $rootDir = dirname($this->outputDir, 2);
        if (!is_dir($rootDir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($rootDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($rootDir);
    }

    public function testDumpWritesFlatSiteIndexWithoutLocaleIndexes(): void
    {
        $repository = $this->createRepository();
        $repository->insert([
            'element_type' => SitemapItemCreateMessage::TYPE_DOCUMENT,
            'element_id' => 1,
            'element_class' => null,
            'site_id' => 0,
            'locale' => 'pl',
            'url' => 'https://example.com/',
            'lastmod' => new \DateTimeImmutable('2026-05-09 09:56:46'),
        ]);
        $repository->insert([
            'element_type' => SitemapItemCreateMessage::TYPE_OBJECT,
            'element_id' => 2,
            'element_class' => self::OBJECT_CLASS,
            'site_id' => 0,
            'locale' => 'pl',
            'url' => 'https://example.com/post',
            'lastmod' => new \DateTimeImmutable('2026-05-09 09:57:22'),
        ]);
        $repository->insert([
            'element_type' => SitemapItemCreateMessage::TYPE_DOCUMENT,
            'element_id' => 3,
            'element_class' => null,
            'site_id' => 0,
            'locale' => 'en',
            'url' => 'https://example.com/en',
            'lastmod' => new \DateTimeImmutable('2026-05-09 10:00:00'),
        ]);

        $dumper = new SitemapDumper(
            $repository,
            new ObjectGeneratorRegistry([$this->createObjectGenerator('post', self::OBJECT_CLASS)]),
            [
                'sites' => [
                    [
                        'id' => 0,
                        'host' => 'example.com',
                        'languages' => ['pl', 'en'],
                    ],
                ],
                'object_generators' => [
                    'post' => self::OBJECT_GENERATOR_CLASS,
                ],
                'output' => [
                    'dir' => $this->outputDir,
                    'max_urls_per_file' => 50000,
                ],
            ]
        );

        self::assertSame(4, $dumper->dump());

        $siteIndex = file_get_contents($this->outputDir . '/sitemap.0.xml');

        self::assertIsString($siteIndex);
        self::assertStringContainsString('https://example.com/sitemap/sitemap.0.pl.documents.xml', $siteIndex);
        self::assertStringContainsString('https://example.com/sitemap/sitemap.0.pl.post.xml', $siteIndex);
        self::assertStringContainsString('https://example.com/sitemap/sitemap.0.en.documents.xml', $siteIndex);
        self::assertStringNotContainsString('https://example.com/sitemap/sitemap.0.pl.xml', $siteIndex);
        self::assertFileDoesNotExist($this->outputDir . '/sitemap.0.pl.xml');
        self::assertStringContainsString('<urlset', (string) file_get_contents($this->outputDir . '/sitemap.0.pl.documents.xml'));
        self::assertStringContainsString('<urlset', (string) file_get_contents($this->outputDir . '/sitemap.0.pl.post.xml'));
        self::assertStringContainsString('<urlset', (string) file_get_contents($this->outputDir . '/sitemap.0.en.documents.xml'));
    }

    public function testDumpWritesImagesForTheirOwnObjectUrlAndSplitsObjectFiles(): void
    {
        $repository = $this->createRepository();
        $entry = [
            'element_type' => SitemapItemCreateMessage::TYPE_OBJECT,
            'element_class' => self::OBJECT_CLASS,
            'site_id' => 0,
            'locale' => 'pl',
            'lastmod' => new \DateTimeImmutable('2026-05-09 09:56:46'),
        ];
        $images = ['https://cdn.example.com/cover.jpg?width=1280&height=720', 'https://cdn.example.com/gallery.jpg'];
        $repository->insert($entry + ['element_id' => 1, 'url' => 'https://example.com/with-images', 'image_urls' => $images]);
        $repository->insert($entry + ['element_id' => 2, 'url' => 'https://example.com/without-images']);

        $dumper = $this->createObjectDumper($repository);

        self::assertSame(3, $dumper->dump());

        $firstFile = simplexml_load_file($this->outputDir . '/sitemap.0.pl.post.xml');
        self::assertInstanceOf(\SimpleXMLElement::class, $firstFile);
        $firstFile->registerXPathNamespace('site', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $firstFile->registerXPathNamespace('image', 'http://www.google.com/schemas/sitemap-image/1.1');
        self::assertSame(
            $images,
            array_map('strval', $firstFile->xpath('/site:urlset/site:url/image:image/image:loc'))
        );

        $secondFile = simplexml_load_file($this->outputDir . '/sitemap-part-2.0.pl.post.xml');
        self::assertInstanceOf(\SimpleXMLElement::class, $secondFile);
        self::assertCount(1, $secondFile->url);
        self::assertSame('https://example.com/without-images', (string) $secondFile->url->loc);
        self::assertCount(0, $secondFile->url->children('http://www.google.com/schemas/sitemap-image/1.1'));

        $index = (string) file_get_contents($this->outputDir . '/sitemap.0.xml');
        self::assertStringContainsString('https://example.com/sitemap/sitemap.0.pl.post.xml', $index);
        self::assertStringContainsString('https://example.com/sitemap/sitemap-part-2.0.pl.post.xml', $index);
    }

    public function testFailedObjectRenderKeepsThePublishedFile(): void
    {
        $repository = $this->createRepository();
        $entry = [
            'element_type' => SitemapItemCreateMessage::TYPE_OBJECT,
            'element_class' => self::OBJECT_CLASS,
            'site_id' => 0,
            'locale' => 'pl',
            'lastmod' => new \DateTimeImmutable('2026-05-09 09:56:46'),
        ];
        $firstId = $repository->insert($entry + ['element_id' => 1, 'url' => 'https://example.com/old']);
        $dumper = $this->createObjectDumper($repository);
        $dumper->dump();
        $path = $this->outputDir . '/sitemap.0.pl.post.xml';
        $published = file_get_contents($path);

        $repository->update($firstId, ['url' => 'https://example.com/new']);
        $repository->insert($entry + [
            'element_id' => 2,
            'url' => 'https://example.com/corrupt-images',
            'image_urls' => [['invalid' => 'https://example.com/image.jpg']],
        ]);

        try {
            $dumper->dump();
            self::fail('Expected malformed stored image data to abort the object render.');
        } catch (\TypeError) {
            self::assertSame($published, file_get_contents($path));
            self::assertSame([], glob($this->outputDir . '/.sitemap-*.tmp'));
        }
    }

    private function createObjectDumper(SitemapItemRepository $repository): SitemapDumper
    {
        return new SitemapDumper(
            $repository,
            new ObjectGeneratorRegistry([$this->createObjectGenerator('post', self::OBJECT_CLASS)]),
            [
                'sites' => [['id' => 0, 'host' => 'example.com', 'languages' => ['pl']]],
                'object_generators' => ['post' => self::OBJECT_GENERATOR_CLASS],
                'output' => ['dir' => $this->outputDir, 'max_urls_per_file' => 1],
            ]
        );
    }

    public function testDumpWritesHreflangAlternatesForSameDocumentElementAcrossLocales(): void
    {
        $repository = $this->createRepository();
        $repository->insert([
            'element_type' => SitemapItemCreateMessage::TYPE_DOCUMENT,
            'element_id' => 10,
            'element_class' => null,
            'site_id' => 0,
            'locale' => 'pl',
            'url' => 'https://example.com/o-nas',
            'lastmod' => new \DateTimeImmutable('2026-05-09 12:00:00'),
        ]);
        $repository->insert([
            'element_type' => SitemapItemCreateMessage::TYPE_DOCUMENT,
            'element_id' => 10,
            'element_class' => null,
            'site_id' => 0,
            'locale' => 'en',
            'url' => 'https://example.com/en/about',
            'lastmod' => new \DateTimeImmutable('2026-05-09 12:00:01'),
        ]);
        $alternates = $repository->fetchAlternatesBySiteTypeAndElementIds(
            0,
            SitemapItemCreateMessage::TYPE_DOCUMENT,
            null,
            [10]
        );
        self::assertArrayHasKey(10, $alternates);
        self::assertCount(2, $alternates[10]);

        $dumper = new SitemapDumper(
            $repository,
            new ObjectGeneratorRegistry([]),
            [
                'sites' => [
                    [
                        'id' => 0,
                        'host' => 'example.com',
                        'languages' => ['pl', 'en'],
                    ],
                ],
                'object_generators' => [],
                'output' => [
                    'dir' => $this->outputDir,
                    'max_urls_per_file' => 50000,
                ],
                'hreflang' => [
                    'enabled' => true,
                    'x_default_language' => 'en',
                ],
            ]
        );

        self::assertSame(3, $dumper->dump());

        $documentsPl = file_get_contents($this->outputDir . '/sitemap.0.pl.documents.xml');
        self::assertIsString($documentsPl);
        self::assertStringContainsString('hreflang="pl"', $documentsPl);
        self::assertStringContainsString('href="https://example.com/o-nas"', $documentsPl);
        self::assertStringContainsString('hreflang="en"', $documentsPl);
        self::assertStringContainsString('href="https://example.com/en/about"', $documentsPl);
        self::assertStringContainsString('hreflang="x-default"', $documentsPl);
    }

    public function testDumpDoesNotWriteHreflangLinksWhenDisabled(): void
    {
        $repository = $this->createRepository();
        $repository->insert([
            'element_type' => SitemapItemCreateMessage::TYPE_DOCUMENT,
            'element_id' => 20,
            'element_class' => null,
            'site_id' => 0,
            'locale' => 'pl',
            'url' => 'https://example.com/oferta',
            'lastmod' => new \DateTimeImmutable('2026-05-09 13:00:00'),
        ]);
        $repository->insert([
            'element_type' => SitemapItemCreateMessage::TYPE_DOCUMENT,
            'element_id' => 20,
            'element_class' => null,
            'site_id' => 0,
            'locale' => 'en',
            'url' => 'https://example.com/en/offer',
            'lastmod' => new \DateTimeImmutable('2026-05-09 13:00:01'),
        ]);

        $dumper = new SitemapDumper(
            $repository,
            new ObjectGeneratorRegistry([]),
            [
                'sites' => [
                    [
                        'id' => 0,
                        'host' => 'example.com',
                        'languages' => ['pl', 'en'],
                    ],
                ],
                'object_generators' => [],
                'output' => [
                    'dir' => $this->outputDir,
                    'max_urls_per_file' => 50000,
                ],
                'hreflang' => [
                    'enabled' => false,
                    'x_default_language' => 'en',
                ],
            ]
        );

        self::assertSame(3, $dumper->dump());

        $documentsPl = file_get_contents($this->outputDir . '/sitemap.0.pl.documents.xml');
        self::assertIsString($documentsPl);
        self::assertStringNotContainsString('<xhtml:link', $documentsPl);
    }

    public function testDumpUsesConfiguredFallbackLanguageForXDefaultWhenPreferredIsMissing(): void
    {
        $repository = $this->createRepository();
        $repository->insert([
            'element_type' => SitemapItemCreateMessage::TYPE_DOCUMENT,
            'element_id' => 30,
            'element_class' => null,
            'site_id' => 0,
            'locale' => 'pl',
            'url' => 'https://example.com/kontakt',
            'lastmod' => new \DateTimeImmutable('2026-05-09 14:00:00'),
        ]);

        $dumper = new SitemapDumper(
            $repository,
            new ObjectGeneratorRegistry([]),
            [
                'sites' => [
                    [
                        'id' => 0,
                        'host' => 'example.com',
                        'languages' => ['pl', 'en'],
                    ],
                ],
                'object_generators' => [],
                'output' => [
                    'dir' => $this->outputDir,
                    'max_urls_per_file' => 50000,
                ],
                'hreflang' => [
                    'enabled' => true,
                    'x_default_language' => 'en',
                    'x_default_fallback_language' => 'pl',
                ],
            ]
        );

        self::assertSame(2, $dumper->dump());

        $documentsPl = file_get_contents($this->outputDir . '/sitemap.0.pl.documents.xml');
        self::assertIsString($documentsPl);
        self::assertStringContainsString('hreflang="pl"', $documentsPl);
        self::assertStringContainsString('hreflang="x-default"', $documentsPl);
        self::assertStringContainsString('href="https://example.com/kontakt"', $documentsPl);
    }

    public function testDumpDoesNotAddXDefaultWhenPreferredIsMissingAndNoFallbackConfigured(): void
    {
        $repository = $this->createRepository();
        $repository->insert([
            'element_type' => SitemapItemCreateMessage::TYPE_DOCUMENT,
            'element_id' => 40,
            'element_class' => null,
            'site_id' => 0,
            'locale' => 'pl',
            'url' => 'https://example.com/pomoc',
            'lastmod' => new \DateTimeImmutable('2026-05-09 15:00:00'),
        ]);

        $dumper = new SitemapDumper(
            $repository,
            new ObjectGeneratorRegistry([]),
            [
                'sites' => [
                    [
                        'id' => 0,
                        'host' => 'example.com',
                        'languages' => ['pl', 'en'],
                    ],
                ],
                'object_generators' => [],
                'output' => [
                    'dir' => $this->outputDir,
                    'max_urls_per_file' => 50000,
                ],
                'hreflang' => [
                    'enabled' => true,
                    'x_default_language' => 'en',
                ],
            ]
        );

        self::assertSame(2, $dumper->dump());

        $documentsPl = file_get_contents($this->outputDir . '/sitemap.0.pl.documents.xml');
        self::assertIsString($documentsPl);
        self::assertStringContainsString('hreflang="pl"', $documentsPl);
        self::assertStringNotContainsString('hreflang="x-default"', $documentsPl);
    }

    private function createRepository(): SitemapItemRepository
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(
            'CREATE TABLE sitemap_item (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                element_type VARCHAR(16) NOT NULL,
                element_id INTEGER NOT NULL,
                element_class VARCHAR(255) DEFAULT NULL,
                site_id INTEGER NOT NULL,
                locale VARCHAR(16) NOT NULL,
                url VARCHAR(2048) NOT NULL,
                lastmod DATETIME NOT NULL,
                priority DOUBLE PRECISION DEFAULT NULL,
                changefreq VARCHAR(16) DEFAULT NULL,
                last_seen_run_token VARCHAR(32) DEFAULT NULL,
                image_urls JSON DEFAULT NULL
            )'
        );

        return new SitemapItemRepository($connection);
    }

    private function createObjectGenerator(string $id, string $objectClass): ObjectGeneratorInterface
    {
        return new class($id, $objectClass) implements ObjectGeneratorInterface {
            public function __construct(
                private readonly string $id,
                private readonly string $objectClass
            ) {
            }

            public function getId(): string
            {
                return $this->id;
            }

            public function getObjectClass(): string
            {
                return $this->objectClass;
            }

            public function buildItem(object $object, int $siteId, string $locale): ?SitemapItemData
            {
                return null;
            }
        };
    }

}
