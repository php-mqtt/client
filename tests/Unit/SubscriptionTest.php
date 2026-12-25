<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\Subscription;
use PHPUnit\Framework\TestCase;

class SubscriptionTest extends TestCase
{
    public function testLiteralTopicLevels(): void
    {
        $this->assertFalse((new Subscription('line.1/temp'))->matchesTopic('lineX1/temp'));
        $this->assertTrue((new Subscription('line[1]/temp'))->matchesTopic('line[1]/temp'));
        $this->assertSame(['42'], (new Subscription('line(1)/+'))->getMatchedWildcards('line(1)/42'));
    }

    public function testMultiLevelWildcardIncludesParent(): void
    {
        $subscription = new Subscription('factory/+/#');

        $this->assertTrue($subscription->matchesTopic('factory/a'));
        $this->assertSame(['a'], $subscription->getMatchedWildcards('factory/a'));
        $this->assertSame(['a', 'b/c'], $subscription->getMatchedWildcards('factory/a/b/c'));
        $this->assertFalse((new Subscription('factory/#'))->matchesTopic('factory2'));
    }

    public function testLeadingWildcardExcludesDollarTopics(): void
    {
        $this->assertFalse((new Subscription('#'))->matchesTopic('$SYS/status'));
        $this->assertFalse((new Subscription('+/status'))->matchesTopic('$SYS/status'));
        $this->assertFalse((new Subscription('$share/group/#'))->matchesTopic('$SYS/status'));
        $this->assertTrue((new Subscription('$SYS/#'))->matchesTopic('$SYS/status'));
        $this->assertTrue((new Subscription('factory/+'))->matchesTopic('factory/$status'));
    }
}
