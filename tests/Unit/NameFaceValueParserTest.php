<?php

namespace Tests\Unit;

use App\Services\Suppliers\NameFaceValueParser;
use Tests\TestCase;

/**
 * The generic name-based face-value fallback for suppliers (Keybin,
 * CodesWholesale) whose API gives no structured denomination at all.
 *
 * Deliberately narrow: only a number standing directly next to a recognised
 * currency code or symbol counts. Confirmed live that leaving every such
 * product at a null face value merges genuinely different denominations of
 * the same brand/region onto one product row (Product::keyFor() falls back
 * to the literal 'VAR' identity slot for a null value) -- this is what
 * prevents that, without guessing at anything the title does not clearly say.
 */
class NameFaceValueParserTest extends TestCase
{
    public function test_an_amount_followed_by_a_currency_code_is_read(): void
    {
        $result = NameFaceValueParser::parse('Steam Gift Card 50 USD - Steam Key - United States');

        $this->assertSame(50.0, $result['amount']);
        $this->assertSame('USD', $result['currency']);
    }

    public function test_a_currency_code_followed_by_an_amount_is_read(): void
    {
        $result = NameFaceValueParser::parse('Xbox Live Gift Card EUR 25 - Europe');

        $this->assertSame(25.0, $result['amount']);
        $this->assertSame('EUR', $result['currency']);
    }

    public function test_a_currency_symbol_against_the_amount_is_read(): void
    {
        $this->assertSame(['amount' => 50.0, 'currency' => 'USD'], NameFaceValueParser::parse('Roblox Gift Card $50'));
        $this->assertSame(['amount' => 20.0, 'currency' => 'GBP'], NameFaceValueParser::parse('PlayStation Gift Card £20'));
        $this->assertSame(['amount' => 15.0, 'currency' => 'EUR'], NameFaceValueParser::parse('Google Play Gift Card €15'));
    }

    public function test_a_decimal_amount_is_read(): void
    {
        $result = NameFaceValueParser::parse('Prepaid Card 9.99 USD');

        $this->assertSame(9.99, $result['amount']);
        $this->assertSame('USD', $result['currency']);
    }

    public function test_a_comma_decimal_amount_is_read(): void
    {
        $result = NameFaceValueParser::parse('Prepaid Card 9,99 EUR');

        $this->assertSame(9.99, $result['amount']);
        $this->assertSame('EUR', $result['currency']);
    }

    /** "EURO"/"USDT" must never be mistaken for the currency code they merely start with. */
    public function test_a_word_that_only_starts_with_a_currency_code_is_not_matched(): void
    {
        $result = NameFaceValueParser::parse('Some Card 50 EUROPE Edition');

        $this->assertNull($result['amount']);
        $this->assertNull($result['currency']);
    }

    /** A plain game key title has nothing to state an amount with -- the ordinary case, must stay null. */
    public function test_a_title_with_no_amount_returns_null(): void
    {
        $result = NameFaceValueParser::parse('DOOM Steam Key GLOBAL');

        $this->assertNull($result['amount']);
        $this->assertNull($result['currency']);
    }

    /** A subscription length is a number too, but never next to a currency -- must not be mistaken for one. */
    public function test_a_non_monetary_number_is_not_mistaken_for_a_face_value(): void
    {
        $result = NameFaceValueParser::parse('Xbox Live GOLD Subscription Card 3 Months Xbox Live GLOBAL');

        $this->assertNull($result['amount']);
        $this->assertNull($result['currency']);
    }

    /** "0 USD" states no real amount and must be treated the same as finding nothing. */
    public function test_a_zero_amount_is_not_treated_as_a_real_denomination(): void
    {
        $result = NameFaceValueParser::parse('Some Card 0 USD Placeholder');

        $this->assertNull($result['amount']);
        $this->assertNull($result['currency']);
    }

    public function test_an_empty_or_null_name_returns_null(): void
    {
        $this->assertSame(['amount' => null, 'currency' => null], NameFaceValueParser::parse(''));
        $this->assertSame(['amount' => null, 'currency' => null], NameFaceValueParser::parse(null));
    }
}
