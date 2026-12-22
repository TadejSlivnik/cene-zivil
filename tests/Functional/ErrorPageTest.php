<?php

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ErrorPageTest extends KernelTestCase
{
    public static function errorPageProvider(): iterable
    {
        yield '404' => ['error404', 'Stran ne obstaja'];
        yield '403' => ['error403', 'Dostop zavrnjen'];
    }

    #[DataProvider('errorPageProvider')]
    public function testErrorPageHasATitle(string $template, string $title): void
    {
        self::bootKernel();

        $html = self::getContainer()->get('twig')->render("@Twig/Exception/$template.html.twig", ['status_code' => 404, 'status_text' => 'Not Found']);

        self::assertStringContainsString("<title>$title | Cene živil</title>", $html);
    }
}
