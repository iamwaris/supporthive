<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Validator;
use LogicException;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    public function testRequiredFieldFails(): void
    {
        $v = Validator::make(['email' => ''], ['email' => 'required|email']);
        self::assertTrue($v->fails());
        self::assertSame('The email field is required.', $v->firstError('email'));
    }

    public function testValidDataPasses(): void
    {
        $v = Validator::make(['email' => ' user@example.com '], ['email' => 'required|email|max:190']);
        self::assertTrue($v->passes());
        self::assertSame('user@example.com', $v->validated()['email']);
    }

    public function testUnruledFieldsAreDropped(): void
    {
        $v = Validator::make(['name' => 'Ada', 'role' => 'admin'], ['name' => 'required|max:50']);
        self::assertTrue($v->passes());
        self::assertArrayNotHasKey('role', $v->validated(), 'mass assignment must not pass through');
    }

    public function testYmdAcceptsARealCalendarDate(): void
    {
        foreach (['2026-10-08', '2024-02-29', '1999-12-31'] as $date) {
            $v = Validator::make(['joining_date' => $date], ['joining_date' => 'nullable|ymd']);
            self::assertTrue($v->passes(), "{$date} should pass");
            self::assertSame($date, $v->validated()['joining_date']);
        }
    }

    /** DateTime would roll 2026-02-30 into March; the round-trip check refuses it. */
    public function testYmdRejectsImpossibleOrLooselyFormattedDates(): void
    {
        $invalid = ['2026-02-30', '2025-02-29', '2026-13-01', '2026-1-5', '08/10/2026', 'next tuesday', '2026-10-08x'];
        foreach ($invalid as $date) {
            $v = Validator::make(['joining_date' => $date], ['joining_date' => 'nullable|ymd']);
            self::assertTrue($v->fails(), "{$date} should fail");
            self::assertSame('The joining date must be a valid date (YYYY-MM-DD).', $v->firstError('joining_date'));
        }
    }

    public function testYmdIsOptionalWhenNullable(): void
    {
        $v = Validator::make(['joining_date' => ''], ['joining_date' => 'nullable|ymd']);
        self::assertTrue($v->passes());
        self::assertNull($v->validated()['joining_date']);
    }

    /** A phone rule: a regex with no `|`, so the rule string still splits correctly. */
    public function testPhoneRule(): void
    {
        $rule = ['phone' => 'nullable|max:30|regex:/^[0-9+()\s-]{7,30}$/'];

        foreach (['+92 300 1234567', '(042) 111-222-333', '0300-1234567'] as $phone) {
            self::assertTrue(Validator::make(['phone' => $phone], $rule)->passes(), "{$phone} should pass");
        }
        foreach (['12345', 'call me', '0300<script>', str_repeat('1', 31)] as $phone) {
            self::assertTrue(Validator::make(['phone' => $phone], $rule)->fails(), "{$phone} should fail");
        }
    }

    /** An amount rule: money (digits, at most 2 decimals) plus the 0..9,999,999,999.99 range. */
    public function testMoneyRuleWithARange(): void
    {
        $rule = ['amount' => 'required|money|between:0,9999999999.99'];

        foreach (['0', '45000', '45000.5', '45000.50', '9999999999.99', ' 1200 '] as $amount) {
            $v = Validator::make(['amount' => $amount], $rule);
            self::assertTrue($v->passes(), "{$amount} should pass");
        }

        $invalid = ['-1', '1.234', '1,000', '1e5', '.5', '5.', 'abc', '10000000000', '9999999999.995', '١'];
        foreach ($invalid as $amount) {
            self::assertTrue(Validator::make(['amount' => $amount], $rule)->fails(), "{$amount} should fail");
        }

        self::assertSame(
            'The amount must be an amount in digits with at most 2 decimal places, e.g. 45000.50.',
            Validator::make(['amount' => '12.345'], $rule)->firstError('amount')
        );
        $optional = Validator::make(['amount' => ''], ['amount' => 'nullable|money']);
        self::assertSame(['amount' => null], $optional->validated());
        self::assertTrue(Validator::make(['amount' => ['1']], $rule)->fails(), 'an array is never money');
    }

    /**
     * Regression: ?q[]=x used to reach compareLength()/in() as an array and
     * die on "Array to string conversion" (a 500). It must simply fail.
     */
    public function testArrayShapedInputFailsStringRulesInsteadOfCrashing(): void
    {
        $input = ['q' => ['x'], 'status' => ['open'], 'name' => ['a', 'b']];

        $validator = Validator::make($input, [
            'q' => 'nullable|max:160',
            'status' => 'nullable|in:open,settled',
            'name' => 'required|min:1',
        ]);

        self::assertTrue($validator->fails());
        self::assertSame(['q', 'status', 'name'], array_keys($validator->errors()));
        self::assertSame([], $validator->validated());
        self::assertTrue(Validator::make(['v' => 'open'], ['v' => 'in:open'])->passes(), 'scalars still pass');
        self::assertTrue(Validator::make(['v' => 7], ['v' => 'max:10'])->passes(), 'a number still compares');
    }

    /**
     * Regression (PAY-1 hotfix): a month rule had a `|` inside its regex, the
     * rule string split it in half, and every request was a 500. Written with
     * lookaheads instead, it stays a plain rule string.
     */
    public function testAMonthRegexWithoutAPipeAcceptsRealMonthsOnly(): void
    {
        $rule = ['period_month' => 'required|regex:/^20\d{2}-(?!00)(?!1[3-9])[01]\d$/'];

        foreach (['2026-01', '2026-09', '2026-10', '2026-12', '2099-06'] as $month) {
            $v = Validator::make(['period_month' => $month], $rule);
            self::assertTrue($v->passes(), "{$month} should pass");
            self::assertSame($month, $v->validated()['period_month']);
        }

        $invalid = ['2026-00', '2026-13', '2026-19', '2026-20', '2026-1', '1999-05', '2026-10x', 'garbage', ''];
        foreach ($invalid as $month) {
            self::assertTrue(Validator::make(['period_month' => $month], $rule)->fails(), "{$month} should fail");
        }
    }

    /** The list form lets a pattern contain `|`, which a rule string cannot. */
    public function testRulesAsAListKeepAPipeInsideARegex(): void
    {
        $rule = ['size' => ['required', 'regex:/^(small|large)$/']];

        self::assertTrue(Validator::make(['size' => 'large'], $rule)->passes());
        self::assertTrue(Validator::make(['size' => 'medium'], $rule)->fails());
        self::assertTrue(Validator::make(['size' => ''], $rule)->fails());
    }

    /** A broken pattern is a developer error and must say so, not surface as a PHP warning. */
    public function testAnInvalidRegexRuleThrowsALogicException(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Invalid regex validation rule');

        Validator::make(['size' => 'small'], ['size' => 'required|regex:/^(small|large)$/']);
    }
}
