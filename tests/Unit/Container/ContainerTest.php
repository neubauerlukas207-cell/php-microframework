<?php

declare(strict_types=1);

namespace Mikro\Tests\Unit\Container;

use Mikro\Container\Container;
use Mikro\Container\ContainerException;
use Mikro\Container\NotFoundException;
use Mikro\Container\ParameterCoercionException;
use Mikro\Http\Request;
use Mikro\Tests\TestCase;

final class ContainerTest extends TestCase
{
    public function testAutowiresDependencyChainAndSharesInstances(): void
    {
        $c = new Container();
        $c->bind(Logger::class, MemoryLogger::class);

        $service = $c->get(UserService::class);

        self::assertInstanceOf(MemoryLogger::class, $service->mailer->logger);
        // stejná instance loggeru v celém grafu i při dalším get()
        self::assertSame($service->logger, $service->mailer->logger);
        self::assertSame($service, $c->get(UserService::class));
        self::assertSame($c, $c->get(Container::class));
    }

    public function testMakeAlwaysCreatesNewInstanceWithOverrides(): void
    {
        $c = new Container();

        $a = $c->make(WithDefaults::class);
        $b = $c->make(WithDefaults::class, ['retries' => 7]);

        self::assertNotSame($a, $b);
        self::assertSame(3, $a->retries);
        self::assertSame(7, $b->retries);
        self::assertNull($a->logger, 'nenavázané rozhraní s výchozím null');
    }

    public function testOptionalDependencyIsInjectedWhenAvailable(): void
    {
        $c = new Container();
        $c->bind(Logger::class, MemoryLogger::class);

        self::assertInstanceOf(MemoryLogger::class, $c->make(WithDefaults::class)->logger);
    }

    public function testSingletonFactoryRunsOnceAndFactoryEveryTime(): void
    {
        $c = new Container();
        $calls = 0;
        $c->singleton('config', static function () use (&$calls): array {
            $calls++;

            return ['debug' => true];
        });
        $c->factory(MemoryLogger::class, static fn (): MemoryLogger => new MemoryLogger());

        self::assertSame(['debug' => true], $c->get('config'));
        self::assertSame(['debug' => true], $c->get('config'));
        self::assertSame(1, $calls);
        self::assertNotSame($c->get(MemoryLogger::class), $c->get(MemoryLogger::class));
    }

    public function testFactoryReceivesContainer(): void
    {
        $c = new Container();
        $c->set('dsn', 'sqlite::memory:');
        $c->singleton('db.label', static function (Container $c): string {
            $dsn = $c->get('dsn');

            return 'db:' . (is_string($dsn) ? $dsn : '?');
        });

        self::assertSame('db:sqlite::memory:', $c->get('db.label'));
    }

    public function testUnboundInterfaceGivesHelpfulError(): void
    {
        $c = new Container();

        try {
            $c->get(Mailer::class);
            self::fail('Čekána výjimka');
        } catch (NotFoundException $e) {
            self::assertStringContainsString('$logger', $e->getMessage());
            self::assertStringContainsString(Mailer::class, $e->getMessage());
            self::assertStringContainsString('bind()', $e->getMessage());
        }
    }

    public function testUnknownServiceIsNotFound(): void
    {
        $c = new Container();

        self::assertFalse($c->has('missing'));
        $this->expectException(NotFoundException::class);
        $c->get('missing');
    }

    public function testCircularDependencyIsReportedWithChain(): void
    {
        $c = new Container();

        try {
            $c->get(CircularA::class);
            self::fail('Čekána výjimka');
        } catch (ContainerException $e) {
            self::assertStringContainsString(
                CircularA::class . ' -> ' . CircularB::class . ' -> ' . CircularA::class,
                $e->getMessage(),
            );
        }
        // po chybě kontejner dál funguje
        self::assertSame([], $c->get(MemoryLogger::class)->messages);
    }

    public function testScalarWithoutDefaultCannotBeResolved(): void
    {
        $c = new Container();

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('$port');
        $c->get(NeedsScalar::class);
    }

    public function testAbstractClassIsNotInstantiable(): void
    {
        $c = new Container();

        self::assertFalse($c->has(AbstractThing::class));
        $this->expectException(ContainerException::class);
        $c->get(AbstractThing::class);
    }

    public function testBindRejectsClassNotImplementingInterface(): void
    {
        $this->expectException(ContainerException::class);

        (new Container())->bind(Logger::class, UserService::class);
    }

    public function testGetVerifiesTypeOfClassServices(): void
    {
        $c = new Container();
        $c->set(MemoryLogger::class, 'not an object');

        $this->expectException(ContainerException::class);
        $c->get(MemoryLogger::class);
    }

    public function testCallResolvesByNameTypeAndContainer(): void
    {
        $c = new Container();
        $c->bind(Logger::class, MemoryLogger::class);
        $request = Request::create('GET', '/');

        $result = $c->call(
            static fn (int $id, Request $request, Logger $logger, string $format = 'json'): array => [$id, $request, $logger, $format],
            ['id' => '42', Request::class => $request],
        );

        self::assertIsArray($result);
        self::assertSame(42, $result[0], 'řetězec z URL převeden na int');
        self::assertSame($request, $result[1]);
        self::assertSame($c->get(Logger::class), $result[2]);
        self::assertSame('json', $result[3]);
    }

    public function testCallCoercesScalarStrings(): void
    {
        $c = new Container();
        $fn = static fn (int $a, float $b, bool $c, ?int $d, string $e): array => [$a, $b, $c, $d, $e];

        self::assertSame([-5, 2.5, false, 0, '007'], $c->call($fn, ['a' => '-5', 'b' => '2.5', 'c' => 'false', 'd' => '0', 'e' => '007']));
        // už typované hodnoty se nemění
        self::assertSame([1, 1.0, true, null, 'x'], $c->call($fn, ['a' => 1, 'b' => 1.0, 'c' => true, 'd' => null, 'e' => 'x']));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function invalidScalars(): iterable
    {
        yield 'int z textu' => [['a' => 'abc']];
        yield 'int s desetinnou částí' => [['a' => '1.5']];
        yield 'int přetečení' => [['a' => '99999999999999999999']];
        yield 'bool' => [['b' => 'maybe']];
    }

    /**
     * @param array<string, string> $params
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidScalars')]
    public function testCallRejectsUncoercibleStrings(array $params): void
    {
        $c = new Container();

        $this->expectException(ParameterCoercionException::class);
        $c->call(static fn (int $a = 0, bool $b = false): int => $a, $params);
    }

    public function testCallSupportsMethodsInvokablesAndStatics(): void
    {
        $c = new Container();
        $c->bind(Logger::class, MemoryLogger::class);

        self::assertSame('hello 5', $c->call([Greeter::class, 'greet'], ['times' => '5']));
        self::assertSame('hello 1', $c->call([new Greeter(new MemoryLogger()), 'greet'], ['times' => 1]));
        self::assertSame('invoked', $c->call(Greeter::class));
        self::assertSame('static 3', $c->call(Greeter::class . '::make', ['n' => '3']));
        // instance controlleru je sdílená a dostala závislosti z kontejneru
        self::assertSame(['greet 5'], $c->get(Greeter::class)->log->messages);
    }

    public function testCallRejectsMissingAndPrivateMethods(): void
    {
        $c = new Container();
        $c->bind(Logger::class, MemoryLogger::class);

        foreach ([[Greeter::class, 'missing'], [Greeter::class, 'secret']] as $target) {
            try {
                $c->call($target);
                self::fail('Čekána výjimka');
            } catch (ContainerException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

interface Logger
{
    public function log(string $message): void;
}

final class MemoryLogger implements Logger
{
    /** @var list<string> */
    public array $messages = [];

    public function log(string $message): void
    {
        $this->messages[] = $message;
    }
}

final class Mailer
{
    public function __construct(public readonly Logger $logger)
    {
    }
}

final class UserService
{
    public function __construct(public readonly Mailer $mailer, public readonly Logger $logger)
    {
    }
}

final class WithDefaults
{
    public function __construct(public readonly int $retries = 3, public readonly ?Logger $logger = null)
    {
    }
}

final class NeedsScalar
{
    public function __construct(public readonly int $port)
    {
    }
}

abstract class AbstractThing
{
}

final class CircularA
{
    public function __construct(public readonly CircularB $b)
    {
    }
}

final class CircularB
{
    public function __construct(public readonly CircularA $a)
    {
    }
}

final class Greeter
{
    public function __construct(public readonly MemoryLogger $log)
    {
    }

    public function greet(int $times): string
    {
        $this->log->log('greet ' . $times);

        return 'hello ' . $times;
    }

    public function __invoke(): string
    {
        return 'invoked';
    }

    public static function make(int $n): string
    {
        return 'static ' . $n;
    }

    protected function secret(): string
    {
        return 'secret';
    }
}
