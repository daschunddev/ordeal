<?php

declare(strict_types=1);

namespace Ordeal\Tests\Bridge\PHPUnit;

use Ordeal\Bridge\PHPUnit\OrdealAssertions;
use Ordeal\Results\ExploredIn;
use Ordeal\Results\Result;
use Ordeal\Results\Trace;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

final class OrdealAssertionsTest extends TestCase
{
    use OrdealAssertions;

    public function test_a_passed_result_passes(): void
    {
        $this->assertCheckPasses(Result::passed(3, ExploredIn::States));
    }

    public function test_a_failed_result_fails_with_the_trace(): void
    {
        $trace = Trace::empty()->then('withdraw(30)', ['balance' => -10]);
        $result = Result::failed('balance >= 0', $trace, ['balance' => 20], 2, ExploredIn::States);

        try {
            $this->assertCheckPasses($result);
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString("FAILED: rule 'balance >= 0'", $e->getMessage());
            $this->assertStringContainsString('withdraw(30)', $e->getMessage());

            return;
        }

        $this->fail('assertCheckPasses() accepted a failed result.');
    }

    public function test_a_limit_reached_result_fails(): void
    {
        $this->expectException(AssertionFailedError::class);

        $this->assertCheckPasses(Result::limitReached(10, ExploredIn::Runs));
    }
}
