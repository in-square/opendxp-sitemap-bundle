<?php

namespace InSquare\OpendxpSitemapBundle\Dumper;

use InSquare\OpendxpSitemapBundle\Message\SitemapItemCreateMessage;
use InSquare\OpendxpSitemapBundle\Registry\ObjectGeneratorRegistry;
use InSquare\OpendxpSitemapBundle\Repository\SitemapItemRepository;
use InSquare\OpendxpSitemapBundle\Util\HostNormalizer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class SitemapDumper
{
    private const OBJECT_READ_BATCH_SIZE = 10;
    private const MAX_FILE_BYTES = 50 * 1024 * 1024;
    private const OBJECT_FILE_HEADER = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
        . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"'
        . ' xmlns:xhtml="http://www.w3.org/1999/xhtml"'
        . " xmlns:image=\"http://www.google.com/schemas/sitemap-image/1.1\">\n";
    private const URLSET_FOOTER = "</urlset>\n";

    private SitemapItemRepository $repository;
    private array $sites;
    private string $outputDir;
    private int $maxUrlsPerFile;
    private array $objectGenerators;
    private ObjectGeneratorRegistry $objectGeneratorRegistry;
    private bool $hreflangEnabled;
    private ?string $xDefaultLanguage;
    private ?string $xDefaultFallbackLanguage;

    public function __construct(
        SitemapItemRepository $repository,
        ObjectGeneratorRegistry $objectGeneratorRegistry,
        #[Autowire('%in_square_opendxp_sitemap%')] array $config
    ) {
        $this->repository = $repository;
        $this->objectGeneratorRegistry = $objectGeneratorRegistry;
        $this->sites = $config['sites'] ?? [];
        $this->objectGenerators = $config['object_generators'] ?? [];

        $output = $config['output'] ?? [];
        $this->outputDir = rtrim((string) ($output['dir'] ?? ''), '/');
        $this->maxUrlsPerFile = (int) ($output['max_urls_per_file'] ?? 50000);

        $hreflang = $config['hreflang'] ?? [];
        $this->hreflangEnabled = (bool) ($hreflang['enabled'] ?? true);
        $configuredXDefault = isset($hreflang['x_default_language']) ? trim((string) $hreflang['x_default_language']) : '';
        $this->xDefaultLanguage = $configuredXDefault !== '' ? $configuredXDefault : null;
        $configuredFallback = isset($hreflang['x_default_fallback_language']) ? trim((string) $hreflang['x_default_fallback_language']) : '';
        $this->xDefaultFallbackLanguage = $configuredFallback !== '' ? $configuredFallback : null;
    }

    public function dump(?int $siteId = null, ?string $locale = null): int
    {
        $this->ensureOutputDir();

        $filesCreated = 0;

        foreach ($this->sites as $siteConfig) {
            $currentSiteId = (int) ($siteConfig['id'] ?? 0);
            if ($siteId !== null && $siteId !== $currentSiteId) {
                continue;
            }

            $host = (string) ($siteConfig['host'] ?? '');
            if ($host === '') {
                continue;
            }

            $languages = $siteConfig['languages'] ?? [];
            $languages = array_values(array_map('strval', $languages));
            if ($locale !== null) {
                $languages = array_values(array_intersect($languages, [$locale]));
            }

            $siteIndexEntries = [];

            foreach ($languages as $language) {
                $documentsFilename = $this->buildDocumentsFileName($currentSiteId, $language);
                $documentsPath = $this->outputDir . '/' . $documentsFilename;

                $documentsLastmod = $this->writeDocumentFile(
                    $documentsPath,
                    $currentSiteId,
                    $language
                );

                if ($documentsLastmod instanceof \DateTimeInterface) {
                    $siteIndexEntries[] = [
                        'path' => $this->buildPublicPath($documentsFilename),
                        'lastmod' => $documentsLastmod,
                    ];
                    $filesCreated++;
                }

                foreach (array_keys($this->objectGenerators) as $generatorName) {
                    $generator = $this->objectGeneratorRegistry->getById((string) $generatorName);
                    if ($generator === null) {
                        continue;
                    }

                    $objectClass = $generator->getObjectClass();
                    $objectFilename = $this->buildObjectFileName($currentSiteId, $language, $generatorName);
                    $parts = $this->writeObjectFiles(
                        $objectFilename,
                        $currentSiteId,
                        $language,
                        $objectClass
                    );

                    foreach ($parts as $entry) {
                        $siteIndexEntries[] = $entry;
                    }
                    $filesCreated += count($parts);
                }

            }

            if ($siteIndexEntries === []) {
                continue;
            }

            $siteIndexFilename = $this->buildSiteIndexFileName($currentSiteId);
            $siteIndexPath = $this->outputDir . '/' . $siteIndexFilename;
            $this->writeSitemapIndex($siteIndexPath, $host, $siteIndexEntries);
            $filesCreated++;
        }

        return $filesCreated;
    }

    private function ensureOutputDir(): void
    {
        if ($this->outputDir === '') {
            throw new \RuntimeException('Sitemap output directory is not configured.');
        }

        if (!is_dir($this->outputDir)) {
            if (!mkdir($this->outputDir, 0775, true) && !is_dir($this->outputDir)) {
                throw new \RuntimeException(sprintf('Unable to create directory: %s', $this->outputDir));
            }
        }
    }

    private function buildDocumentsFileName(int $siteId, string $locale): string
    {
        return sprintf('sitemap.%d.%s.documents.xml', $siteId, $locale);
    }

    private function buildObjectFileName(int $siteId, string $locale, string $generatorName): string
    {
        return sprintf('sitemap.%d.%s.%s.xml', $siteId, $locale, $generatorName);
    }

    private function buildLocaleIndexFileName(int $siteId, string $locale): string
    {
        return sprintf('sitemap.%d.%s.xml', $siteId, $locale);
    }

    private function buildSiteIndexFileName(int $siteId): string
    {
        return sprintf('sitemap.%d.xml', $siteId);
    }

    private function buildPublicPath(string $filename): string
    {
        $normalizedDir = str_replace('\\', '/', $this->outputDir);
        $publicMarker = '/public/';
        $position = strpos($normalizedDir, $publicMarker);
        if ($position === false) {
            return '/' . ltrim($filename, '/');
        }

        $relative = substr($normalizedDir, $position + strlen($publicMarker));
        $relative = trim($relative, '/');
        if ($relative === '') {
            return '/' . ltrim($filename, '/');
        }

        return '/' . $relative . '/' . ltrim($filename, '/');
    }

    /**
     * @return list<array{path: string, lastmod: ?\DateTimeInterface}>
     */
    private function writeObjectFiles(string $filename, int $siteId, string $locale, string $elementClass): array
    {
        $entries = [];
        $stagedFiles = [];
        $afterId = 0;
        $part = 0;
        $file = null;
        $urls = 0;
        $bytes = 0;
        $maxUrls = min(50000, max(1, $this->maxUrlsPerFile));
        $framingBytes = strlen(self::OBJECT_FILE_HEADER) + strlen(self::URLSET_FOOTER);
        $writer = new \XMLWriter();
        $writer->openMemory();

        try {
            while (($rows = $this->repository->fetchObjectBatchAfterId(
                $siteId,
                $locale,
                $elementClass,
                $afterId,
                self::OBJECT_READ_BATCH_SIZE
            )) !== []) {
                $alternatesByElementId = $this->buildAlternatesByElementId(
                    $siteId,
                    SitemapItemCreateMessage::TYPE_OBJECT,
                    $elementClass,
                    $rows
                );

                foreach ($rows as $row) {
                    $afterId = (int) $row['id'];
                    $lastmod = $this->normalizeLastmod($row['lastmod'] ?? null);
                    $images = $row['image_urls'] === null
                        ? []
                        : json_decode($row['image_urls'], true, flags: JSON_THROW_ON_ERROR);
                    $this->writeUrl($writer, $row, $alternatesByElementId, $lastmod, $images);
                    $xml = $writer->outputMemory() . "\n";
                    $rowBytes = strlen($xml);

                    if ($rowBytes + $framingBytes > self::MAX_FILE_BYTES) {
                        throw new \RuntimeException(sprintf('Sitemap entry %d exceeds the XML file size limit.', $afterId));
                    }

                    if ($file !== null && ($urls >= $maxUrls || $bytes + $rowBytes > self::MAX_FILE_BYTES)) {
                        $this->writeBytes($file, self::URLSET_FOOTER);
                        fclose($file);
                        $file = null;
                    }

                    if ($file === null) {
                        $partFilename = $part === 0
                            ? $filename
                            : sprintf('sitemap-part-%d.%s', $part + 1, substr($filename, strlen('sitemap.')));
                        $stagedPath = $this->outputDir . '/.sitemap-' . bin2hex(random_bytes(16)) . '.tmp';
                        $file = fopen($stagedPath, 'xb');
                        if ($file === false) {
                            throw new \RuntimeException(sprintf('Unable to open sitemap file: %s', $partFilename));
                        }
                        $stagedFiles[$stagedPath] = $this->outputDir . '/' . $partFilename;
                        $this->writeBytes($file, self::OBJECT_FILE_HEADER);
                        $entries[$part] = ['path' => $this->buildPublicPath($partFilename), 'lastmod' => null];
                        $part++;
                        $urls = 0;
                        $bytes = $framingBytes;
                    }

                    $this->writeBytes($file, $xml);
                    $urls++;
                    $bytes += $rowBytes;
                    $maxLastmod = $entries[$part - 1]['lastmod'];
                    if ($lastmod !== null && ($maxLastmod === null || $lastmod > $maxLastmod)) {
                        $entries[$part - 1]['lastmod'] = $lastmod;
                    }
                }
            }

            if ($file !== null) {
                $this->writeBytes($file, self::URLSET_FOOTER);
                fclose($file);
                $file = null;
            }

            foreach ($stagedFiles as $stagedPath => $publishedPath) {
                if (!rename($stagedPath, $publishedPath)) {
                    throw new \RuntimeException(sprintf('Unable to publish sitemap file: %s', $publishedPath));
                }
                unset($stagedFiles[$stagedPath]);
            }
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            foreach ($stagedFiles as $stagedPath => $publishedPath) {
                unlink($stagedPath);
            }
        }

        return $entries;
    }

    /** @param resource $file */
    private function writeBytes($file, string $xml): void
    {
        if (fwrite($file, $xml) !== strlen($xml)) {
            throw new \RuntimeException('Unable to write the complete object sitemap file.');
        }
    }

    private function writeDocumentFile(string $filePath, int $siteId, string $locale): ?\DateTimeInterface
    {
        $offset = 0;
        $rows = $this->repository->fetchBatchBySiteLocaleAndType(
            $siteId,
            $locale,
            SitemapItemCreateMessage::TYPE_DOCUMENT,
            $this->maxUrlsPerFile,
            $offset
        );
        if ($rows === []) {
            return null;
        }

        $writer = new \XMLWriter();
        $writer->openURI($filePath);
        $writer->setIndent(true);
        $writer->setIndentString('  ');
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement('urlset');
        $writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $writer->writeAttribute('xmlns:xhtml', 'http://www.w3.org/1999/xhtml');

        $maxLastmod = null;

        while ($rows !== []) {
            $alternatesByElementId = $this->buildAlternatesByElementId(
                $siteId,
                SitemapItemCreateMessage::TYPE_DOCUMENT,
                null,
                $rows
            );

            foreach ($rows as $row) {
                $lastmod = $this->normalizeLastmod($row['lastmod'] ?? null);
                $this->writeUrl($writer, $row, $alternatesByElementId, $lastmod);
                if ($lastmod !== null && ($maxLastmod === null || $lastmod > $maxLastmod)) {
                    $maxLastmod = $lastmod;
                }
            }

            $offset += $this->maxUrlsPerFile;
            $rows = $this->repository->fetchBatchBySiteLocaleAndType(
                $siteId,
                $locale,
                SitemapItemCreateMessage::TYPE_DOCUMENT,
                $this->maxUrlsPerFile,
                $offset
            );
        }

        $writer->endElement();
        $writer->endDocument();
        $writer->flush();

        return $maxLastmod;
    }

    /** @param list<string> $images */
    private function writeUrl(
        \XMLWriter $writer,
        array $row,
        array $alternatesByElementId,
        ?\DateTimeInterface $lastmod,
        array $images = []
    ): void {
        $writer->startElement('url');
        $writer->writeElement('loc', (string) $row['url']);

        if ($this->hreflangEnabled) {
            $this->writeAlternateLinks($writer, $row, $alternatesByElementId);
        }

        if ($lastmod !== null) {
            $writer->writeElement('lastmod', $lastmod->format(DATE_ATOM));
        }

        if (!empty($row['changefreq'])) {
            $writer->writeElement('changefreq', (string) $row['changefreq']);
        }

        if ($row['priority'] !== null && $row['priority'] !== '') {
            $writer->writeElement('priority', (string) $row['priority']);
        }

        foreach ($images as $url) {
            $writer->startElement('image:image');
            $writer->writeElement('image:loc', $url);
            $writer->endElement();
        }

        $writer->endElement();
    }

    private function writeSitemapIndex(string $filePath, string $host, array $entries): void
    {
        $writer = new \XMLWriter();
        $writer->openURI($filePath);
        $writer->setIndent(true);
        $writer->setIndentString('  ');
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement('sitemapindex');
        $writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');

        $baseHost = HostNormalizer::normalize($host);

        foreach ($entries as $entry) {
            $writer->startElement('sitemap');
            $writer->writeElement('loc', $baseHost . $entry['path']);

            $lastmod = $entry['lastmod'] ?? null;
            if ($lastmod instanceof \DateTimeInterface) {
                $writer->writeElement('lastmod', $lastmod->format(DATE_ATOM));
            }

            $writer->endElement();
        }

        $writer->endElement();
        $writer->endDocument();
        $writer->flush();
    }

    private function normalizeLastmod(mixed $value): ?\DateTimeInterface
    {
        if ($value instanceof \DateTimeInterface) {
            return $value;
        }

        if (is_int($value)) {
            return (new \DateTimeImmutable('@' . $value))
                ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        }

        if (is_string($value) && $value !== '') {
            try {
                return new \DateTimeImmutable($value);
            } catch (\Exception) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, string>>
     */
    private function buildAlternatesByElementId(
        int $siteId,
        string $elementType,
        ?string $elementClass,
        array $rows
    ): array {
        if (!$this->hreflangEnabled) {
            return [];
        }

        $elementIds = [];
        foreach ($rows as $row) {
            $elementId = (int) ($row['element_id'] ?? 0);
            if ($elementId > 0) {
                $elementIds[] = $elementId;
            }
        }

        $rawAlternates = $this->repository->fetchAlternatesBySiteTypeAndElementIds(
            $siteId,
            $elementType,
            $elementClass,
            $elementIds
        );

        $result = [];
        foreach ($rawAlternates as $elementId => $alternates) {
            $links = [];

            foreach ($alternates as $alternate) {
                $locale = $this->normalizeHreflang((string) ($alternate['locale'] ?? ''));
                $url = (string) ($alternate['url'] ?? '');

                if ($locale === '' || $url === '') {
                    continue;
                }

                $links[$locale] = $url;
            }

            if ($links === []) {
                continue;
            }

            ksort($links);
                $links = $this->appendXDefault($links);
                $result[(int) $elementId] = $links;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, array<string, string>> $alternatesByElementId
     */
    private function writeAlternateLinks(\XMLWriter $writer, array $row, array $alternatesByElementId): void
    {
        $elementId = (int) ($row['element_id'] ?? 0);
        if ($elementId <= 0) {
            return;
        }

        $links = $alternatesByElementId[$elementId] ?? [];
        $currentLocale = $this->normalizeHreflang((string) ($row['locale'] ?? ''));
        $currentUrl = (string) ($row['url'] ?? '');

        if ($currentLocale !== '' && $currentUrl !== '') {
            $links[$currentLocale] = $currentUrl;
        }

        if ($links === []) {
            return;
        }

        ksort($links);
        $links = $this->appendXDefault($links);

        foreach ($links as $hreflang => $href) {
            $writer->startElement('xhtml:link');
            $writer->writeAttribute('rel', 'alternate');
            $writer->writeAttribute('hreflang', $hreflang);
            $writer->writeAttribute('href', $href);
            $writer->endElement();
        }
    }

    /**
     * @param array<string, string> $links
     *
     * @return array<string, string>
     */
    private function appendXDefault(array $links): array
    {
        if ($links === []) {
            return $links;
        }

        if ($this->xDefaultLanguage !== null) {
            $configured = $this->normalizeHreflang($this->xDefaultLanguage);
            if (isset($links[$configured])) {
                $links['x-default'] = $links[$configured];

                return $links;
            }
        }

        if ($this->xDefaultFallbackLanguage !== null) {
            $fallback = $this->normalizeHreflang($this->xDefaultFallbackLanguage);
            if ($fallback !== '' && isset($links[$fallback])) {
                $links['x-default'] = $links[$fallback];
            }
        }

        return $links;
    }

    private function normalizeHreflang(string $language): string
    {
        $language = trim($language);
        if ($language === '') {
            return '';
        }

        $parts = preg_split('/[-_]/', $language) ?: [];
        if ($parts === []) {
            return strtolower($language);
        }

        $primary = strtolower((string) array_shift($parts));
        $normalized = [$primary];

        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part === '') {
                continue;
            }

            if (strlen($part) === 4) {
                $normalized[] = ucfirst(strtolower($part));
                continue;
            }

            $normalized[] = strtoupper($part);
        }

        return implode('-', $normalized);
    }
}
