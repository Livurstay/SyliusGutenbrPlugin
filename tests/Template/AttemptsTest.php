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

final class AttemptsTest extends TestCase
{
    public function testUnlinkedAttemptIsDisplayedAndEscaped(): void
    {
        $stubs = new ArrayLoader([
            '@SyliusAdmin/shared/layout/base.html.twig' => '{% block title %}{% endblock %}{% block body %}{% endblock %}',
            '@SyliusAdmin/shared/crud/common/sidebar.html.twig' => '',
            '@SyliusAdmin/shared/crud/common/navbar.html.twig' => '',
        ]);
        $twig = new Environment(new ChainLoader([$stubs, new FilesystemLoader(dirname(__DIR__, 2) . '/templates')]), ['autoescape' => 'html']);
        $twig->addFilter(new TwigFilter('trans', static fn (string $value): string => $value));
        $twig->addFunction(new TwigFunction('path', static fn (): string => '/'));
        $html = $twig->render('admin/gutenbr_generation/attempts.html.twig', ['attempts' => [[
            'id' => 1, 'attemptKey' => '<key>', 'createdAt' => new \DateTimeImmutable(), 'finishedAt' => null,
            'adminId' => 2, 'channel' => ['name' => 'Main'], 'serviceCode' => 'service', 'resourceType' => 'product',
            'resourceId' => null, 'draftId' => 'draft', 'status' => 'unknown', 'safeError' => null, 'generation' => null, 'response' => ['text' => '<script>alert(1)</script>'],
        ]]]);

        self::assertStringContainsString('&lt;key&gt;', $html);
        self::assertStringContainsString('gutenbr_attempt.status.unknown', $html);
        self::assertStringContainsString('draft', $html);
        self::assertStringNotContainsString('<key>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;\/script&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
    }
}
