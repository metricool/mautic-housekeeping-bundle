<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use MauticPlugin\HousekeepingBundle\Service\DatabaseValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseValueTest extends TestCase
{
    /**
     * Reads whole numbers given as integers and as text.
     *
     * @dataProvider wholeNumberProvider
     *
     * @param mixed $value    the value the database returned
     * @param int   $expected the number it holds
     *
     * @return void
     */
    #[DataProvider('wholeNumberProvider')]
    public function testReadsAWholeNumber(mixed $value, int $expected): void
    {
        $this->assertSame($expected, DatabaseValue::toInt($value));
    }

    /**
     * Returns values that hold a whole number, with that number.
     *
     * @return \Generator<string, array{mixed, int}>
     */
    public static function wholeNumberProvider(): \Generator
    {
        yield 'an integer' => [7, 7];
        yield 'digits' => ['12', 12];
        yield 'a minus sign' => ['-3', -3];
        yield 'leading zeros' => ['007', 7];
        yield 'past the largest integer' => ['99999999999999999999', PHP_INT_MAX];
    }

    /**
     * Rejects every value that does not hold a whole number, naming only its type.
     *
     * @dataProvider notWholeNumberProvider
     *
     * @param mixed  $value the value the database returned
     * @param string $type  the type the error names
     *
     * @return void
     */
    #[DataProvider('notWholeNumberProvider')]
    public function testRejectsAValueThatIsNotAWholeNumber(mixed $value, string $type): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned '.$type.' where a whole number was expected.');

        DatabaseValue::toInt($value);
    }

    /**
     * Returns values that do not hold a whole number, with the type the error names.
     *
     * @return \Generator<string, array{mixed, string}>
     */
    public static function notWholeNumberProvider(): \Generator
    {
        yield 'NULL' => [null, 'null'];
        yield 'empty text' => ['', 'string'];
        yield 'letters' => ['abc', 'string'];
        yield 'a fraction' => ['1.5', 'string'];
        yield 'a leading space' => [' 5', 'string'];
        yield 'a plus sign' => ['+5', 'string'];
        yield 'a float' => [1.5, 'float'];
        yield 'a boolean' => [true, 'bool'];
        yield 'an array' => [[], 'array'];
        yield 'an object' => [new \stdClass(), 'stdClass'];
    }

    /**
     * Reads NULL as null and any other value as a whole number.
     *
     * @return void
     */
    public function testReadsANullableWholeNumber(): void
    {
        $this->assertNull(DatabaseValue::toNullableInt(null));
        $this->assertSame(4, DatabaseValue::toNullableInt('4'));
    }

    /**
     * Rejects a nullable value that holds neither NULL nor a whole number.
     *
     * @return void
     */
    public function testRejectsANullableValueThatIsNotAWholeNumber(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned string where a whole number was expected.');

        DatabaseValue::toNullableInt('x');
    }

    /**
     * Reads 1 as true, and 0, NULL and a missing row as false.
     *
     * @dataProvider flagProvider
     *
     * @param mixed $value    the value the database returned
     * @param bool  $expected the condition it holds
     *
     * @return void
     */
    #[DataProvider('flagProvider')]
    public function testReadsAFlag(mixed $value, bool $expected): void
    {
        $this->assertSame($expected, DatabaseValue::toFlag($value));
    }

    /**
     * Returns the values a computed condition can have, with what each one means.
     *
     * @return \Generator<string, array{mixed, bool}>
     */
    public static function flagProvider(): \Generator
    {
        yield 'the integer 1' => [1, true];
        yield 'the text 1' => ['1', true];
        yield 'true' => [true, true];
        yield 'the integer 0' => [0, false];
        yield 'the text 0' => ['0', false];
        yield 'a missing row' => [false, false];
        yield 'NULL' => [null, false];
    }

    /**
     * Rejects a value that is not a computed condition.
     *
     * @dataProvider notFlagProvider
     *
     * @param mixed  $value the value the database returned
     * @param string $type  the type the error names
     *
     * @return void
     */
    #[DataProvider('notFlagProvider')]
    public function testRejectsAValueThatIsNotAFlag(mixed $value, string $type): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned '.$type.' where 1, 0 or NULL was expected.');

        DatabaseValue::toFlag($value);
    }

    /**
     * Returns values that are not a computed condition, with the type the error names.
     *
     * @return \Generator<string, array{mixed, string}>
     */
    public static function notFlagProvider(): \Generator
    {
        yield 'the integer 2' => [2, 'int'];
        yield 'a word' => ['yes', 'string'];
        yield 'empty text' => ['', 'string'];
    }

    /**
     * Reads text as it is, and rejects any other value.
     *
     * @return void
     */
    public function testReadsTextOnly(): void
    {
        $this->assertSame('prefix_table_leads', DatabaseValue::toText('prefix_table_leads'));

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned int where text was expected.');

        DatabaseValue::toText(5);
    }

    /**
     * Reads a list of whole numbers in its order, and rejects a list with any other value.
     *
     * @return void
     */
    public function testReadsAListOfWholeNumbers(): void
    {
        $this->assertSame([3, 1, 2], DatabaseValue::toIntList(['3', 1, '2']));
        $this->assertSame([], DatabaseValue::toIntList([]));

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned null where a whole number was expected.');

        DatabaseValue::toIntList(['1', null]);
    }

    /**
     * Reads a list of texts in its order, and rejects a list with any other value.
     *
     * @return void
     */
    public function testReadsAListOfTexts(): void
    {
        $this->assertSame(['email', 'phone'], DatabaseValue::toTextList(['email', 'phone']));

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned null where text was expected.');

        DatabaseValue::toTextList(['email', null]);
    }
}
