<?php

declare(strict_types=1);

namespace App\Tests\Access;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pin inheritance and explicit vetoes independently of transport behavior.
 *
 * @phpstan-type Rule array{policy?: string, state?: string, permit?: list<string>, deny?: list<string>}
 */
final class PolicyTest extends TestCase
{
    /**
     * A caller has developers and employees, but no admin role.
     *
     * @param Rule $service
     * @param Rule $tool
     */
    #[DataProvider('rules')]
    public function testDecision(array $service, array $tool, Decision $expected): void
    {
        $caller = new Principal('a', 'alex', ['developers', 'employees']);
        $policy = Policy::fromConfig((object) $service);
        $child = Policy::fromConfig((object) $tool);

        self::assertSame($expected, $policy->decide($caller, Decision::Deny, $child));
    }

    /** @return iterable<string, array{Rule, Rule, Decision}> */
    public static function rules(): iterable
    {
        $allow = ['permit' => ['developers']];
        $veto = ['deny' => ['employees']];
        $requireAdmin = ['permit' => ['admins']];
        yield 'default deny' => [[], [], Decision::Deny];
        yield 'inherited hold' => [['policy' => 'hold'], ['policy' => 'inherit'], Decision::Hold];
        yield 'nearest fallback' => [['policy' => 'hold'], ['policy' => 'permit'], Decision::Permit];
        yield 'explicit service grant' => [$allow, ['policy' => 'hold'], Decision::Permit];
        yield 'forced parent hold' => [['state' => 'hold'], $allow, Decision::Hold];
        yield 'forced child hold' => [$allow, ['state' => 'hold'], Decision::Hold];
        yield 'service veto' => [$veto, $allow, Decision::Deny];
        yield 'tool veto' => [$allow, $veto, Decision::Deny];
        yield 'required service group' => [$requireAdmin, $allow, Decision::Deny];
        yield 'required tool group' => [$allow, $requireAdmin, Decision::Deny];
        yield 'parent hidden' => [['policy' => 'hidden'], $allow, Decision::Hidden];
        yield 'child hidden' => [$allow, ['policy' => 'hidden'], Decision::Hidden];
    }
}
