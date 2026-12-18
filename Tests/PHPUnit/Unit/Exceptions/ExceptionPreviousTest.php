<?php
namespace exface\Core\Tests\PHPUnit\Unit\Exceptions;

use exface\Core\Exceptions\RuntimeException;
use PHPUnit\Framework\TestCase;

/**
 * Covers previous-exception lookup without requiring a Workbench or persisted model.
 */
class ExceptionPreviousTest extends TestCase
{
    /**
     * An exception without a previous cause has no match, even for its own class.
     *
     * @return void
     */
    public function testNoPreviousExceptionReturnsNull() : void
    {
        $exception = new RuntimeException('Outer');

        self::assertNull($exception->findPrevious(RuntimeException::class));
    }

    /**
     * Lookup returns the nearest matching previous exception.
     *
     * @return void
     */
    public function testImmediateMatchIsReturnedFirst() : void
    {
        $root = new \LogicException('Root');
        $previous = new \LogicException('Previous', 0, $root);
        $exception = new RuntimeException('Outer', null, $previous);

        self::assertSame($previous, $exception->findPrevious(\LogicException::class));
        self::assertSame($previous, $exception->findPrevious(\Throwable::class));
    }

    /**
     * Lookup advances through both Workbench and native exception wrappers.
     *
     * @return void
     */
    public function testFindsDeeperMatchAcrossWrappers() : void
    {
        $root = new \LogicException('Root');
        $native = new \RuntimeException('Native wrapper', 0, $root);
        $previous = new RuntimeException('Workbench wrapper', null, $native);
        $exception = new RuntimeException('Outer', null, $previous);

        self::assertSame($root, $exception->findPrevious(\LogicException::class));
        self::assertSame($root, $previous->findPrevious(\LogicException::class));
    }

    /**
     * A nonmatching chain terminates instead of checking the first cause forever.
     *
     * @return void
     */
    public function testNonmatchingChainReturnsNull() : void
    {
        $root = new \RuntimeException('Root');
        $previous = new RuntimeException('Previous', null, $root);
        $exception = new RuntimeException('Outer', null, $previous);

        self::assertNull($exception->findPrevious(\LogicException::class));
    }
}
