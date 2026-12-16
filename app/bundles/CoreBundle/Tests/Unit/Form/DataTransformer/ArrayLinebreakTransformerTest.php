<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Form\DataTransformer;

use Mautic\CoreBundle\Form\DataTransformer\ArrayLinebreakTransformer;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;

final class ArrayLinebreakTransformerTest extends TestCase
{
    /**
     * @param array<string>|string|null $value
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('transformProvider')]
    public function testTransform(array|string|null $value, string $expected): void
    {
        $transformer = new ArrayLinebreakTransformer();
        Assert::assertSame($expected, $transformer->transform($value));
    }

    /**
     * @return \Generator<array{array<string>|string|null, string}>
     */
    public static function transformProvider(): \Generator
    {
        yield 'null' => [null, ''];
        yield 'empty string given by the textarea' => ['', ''];
        yield 'string already transformed' => ["value A\nvalue B", "value A\nvalue B"];
        yield 'empty array' => [[], ''];
        yield 'one value' => [['value A'], 'value A'];
        yield 'several values' => [['value A', 'value B'], "value A\nvalue B"];
    }

    /**
     * @param array<string> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('reverseTransformProvider')]
    public function testReverseTransform(?string $value, array $expected): void
    {
        $transformer = new ArrayLinebreakTransformer();
        Assert::assertSame($expected, $transformer->reverseTransform($value));
    }

    /**
     * @return \Generator<array{string|null, array<string>}>
     */
    public static function reverseTransformProvider(): \Generator
    {
        yield 'null' => [null, []];
        yield 'empty string' => ['', []];
        yield 'several lines' => ["value A\n value B ", ['value A', 'value B']];
    }
}
