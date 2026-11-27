<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Tests\Template;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class GenerationShowTest extends TestCase
{
    public function testGeneratedHtmlIsDisplayedAsText(): void
    {
        $filesystem = new FilesystemLoader(dirname(__DIR__, 2) . '/templates');
        $stubs = new ArrayLoader([
            '@SyliusAdmin/shared/layout/base.html.twig' => '{% block title %}{% endblock %}{% block body %}{% endblock %}',
            '@SyliusAdmin/shared/crud/common/sidebar.html.twig' => '',
            '@SyliusAdmin/shared/crud/common/navbar.html.twig' => '',
        ]);
        $twig = new Environment(new ChainLoader([$stubs, $filesystem]), ['autoescape' => 'html']);
        $twig->addFilter(new TwigFilter('trans', static fn (string $value): string => $value));
        $twig->addFunction(new TwigFunction('path', static fn (): string => '/'));

        $response = '<b>Texte</b><script>alert("XSS")</script>';
        $html = $twig->render('admin/gutenbr_generation/show.html.twig', [
            'generation' => [
                'id' => 1, 'errorMessage' => null, 'status' => ['value' => 'generated'],
                'channel' => null, 'resourceType' => 'product', 'resourceId' => 1,
                'locale' => 'fr_FR', 'lang' => 'fr', 'serviceCode' => 'test',
                'writerCode' => null, 'cost' => null, 'attempts' => 1,
                'createdAt' => new \DateTimeImmutable(), 'generatedAt' => null, 'appliedAt' => null,
                'jobId' => null, 'batchId' => null, 'responses' => [$response],
                'inputPayload' => [], 'rawResponse' => null,
            ],
        ]);

        self::assertStringContainsString('&lt;b&gt;Texte&lt;/b&gt;&lt;script&gt;alert(&quot;XSS&quot;)&lt;/script&gt;', $html);
        self::assertStringNotContainsString($response, $html);
    }
}
