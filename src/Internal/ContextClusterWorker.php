<?php declare(strict_types=1);

namespace Amp\Cluster\Internal;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Cluster\ClusterException;
use Amp\Cluster\ClusterWorker;
use Amp\Cluster\ClusterWorkerMessage;
use Amp\DeferredCancellation;
use Amp\ForbidCloning;
use Amp\ForbidSerialization;
use Amp\Future;
use Amp\Interval;
use Amp\Parallel\Context\Context;
use Amp\Parallel\Context\ContextException;
use Amp\Parallel\Context\ProcessContext;
use Amp\Pipeline\Queue;
use Amp\Socket\Socket;
use Amp\Sync\ChannelException;
use Amp\TimeoutCancellation;
use Monolog\Handler\HandlerInterface as MonologHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Psr\Log\AbstractLogger;
use function Amp\async;
use function Amp\now;
use function Amp\weakClosure;

/**
 * @template-covariant TReceive
 * @template TSend
 *
 * @implements ClusterWorker<TSend>
 *
 * @internal
 */
final class ContextClusterWorker extends AbstractLogger implements ClusterWorker
{
    use ForbidCloning;
    use ForbidSerialization;

    /** @var float Last time the worker sent a message. */
    private float $lastActivity;

    /** @var float Cached current time to avoid syscall on each message. */
    private float $now;

    private readonly Future $joinFuture;

    /** @var float|null Time shutdown was requested; from then on the shutdown timeout bounds the worker, not pings. */
    private ?float $shutdownRequestedAt = null;

    /**
     * @param positive-int $id
     * @param Context<mixed, WorkerMessage|null, WatcherMessage|null> $context
     * @param Queue<ClusterWorkerMessage<TReceive, TSend>> $queue
     */
    public function __construct(
        private readonly int $id,
        private readonly Context $context,
        private readonly Socket $socket,
        private readonly Queue $queue,
        private readonly DeferredCancellation $deferredCancellation,
        private readonly Logger $logger,
    ) {
        $this->lastActivity = $this->now = now();
        $this->joinFuture = async($this->context->join(...));
    }

    #[\Override]
    public function getId(): int
    {
        return $this->id;
    }

    #[\Override]
    public function send(mixed $data): void
    {
        $this->context->send(new WatcherMessage(WatcherMessageType::Data, $data));
    }

    /**
     * Run the worker.
     *
     * @param float $pingTimeout Seconds without activity before the watcher considers a worker dead
     *    or null to wait indefinitely.
     * @param float|null $shutdownTimeout The maximum time to wait for the worker to shut down, in seconds,
     *    and terminates it.
     */
    public function run(float $pingTimeout, ?float $shutdownTimeout): void
    {
        $interval = new Interval(1, weakClosure(function () use ($pingTimeout, $shutdownTimeout): void {
            $this->now = now();

            // A worker shutting down no longer answers pings, e.g. while draining connections.
            if ($this->shutdownRequestedAt !== null) {
                if ($shutdownTimeout !== null && $this->shutdownRequestedAt < $this->now - $shutdownTimeout) {
                    $this->close(new ClusterException(\sprintf(
                        'Did not exit within %g seconds of shutting down',
                        $shutdownTimeout,
                    )));
                }
                return;
            }

            if ($this->lastActivity + 1.0 < $this->now - $pingTimeout) {
                $this->close(new ClusterException(\sprintf('No response to pings within %g seconds', $pingTimeout)));
                return;
            }

            if ($this->lastActivity >= $this->now - $pingTimeout / 2.0) {
                return;
            }

            try {
                $this->context->send(new WatcherMessage(WatcherMessageType::Ping, 0));
            } catch (\Throwable $exception) {
                $this->close(new ClusterException(
                    'Sending a ping failed: ' . $exception->getMessage(),
                    previous: $exception,
                ));
            }
        }), reference: false);

        $this->lastActivity = $this->now;

        $cancellation = $this->deferredCancellation->getCancellation();

        try {
            /** @var WorkerMessage|null $message Null sent when shutdown is requested. */
            while ($message = $this->context->receive($cancellation)) {
                $this->lastActivity = $this->now;

                match ($message->type) {
                    WorkerMessageType::Pong => null,

                    WorkerMessageType::Data => $this->queue
                        ->pushAsync(new ClusterWorkerMessage($this, $message->data))
                        ->ignore(),

                    WorkerMessageType::Log => $this->handleLogRecord($message->data),
                };
            }

            // Only the join timeout is caught here. Cancelling the receive above is thrown from the catch below.
            try {
                if ($shutdownTimeout === null) {
                    $this->joinFuture->await();
                } else {
                    $this->joinFuture->await(new TimeoutCancellation($shutdownTimeout));
                }
            } catch (CancelledException $exception) {
                /** @psalm-suppress PossiblyNullArgument Only reached if a shutdown timeout is set. */
                $this->close(new ClusterException(\sprintf(
                    'Did not exit within %g seconds of shutting down',
                    $shutdownTimeout,
                ), previous: $exception));

                // Give it a second to reap the result. Generally this never should time out, unless something is
                // seriously broken.
                $this->joinFuture->await(new TimeoutCancellation(1));
            }
        } catch (\Throwable $exception) {
            $this->joinFuture->ignore();

            // If execution was cancelled, throw that exception.
            $cancellation->throwIfRequested();

            // Otherwise throw the exception caught above.
            throw $exception;
        } finally {
            $interval->disable();
            $this->close();
        }
    }

    /**
     * Passes a log record sent by the worker to each handler of the watcher's logger.
     *
     * @param array|LogRecord $record Array for Monolog v1.x or 2.x and {@see LogRecord} for v3.x.
     *
     * @psalm-suppress PossiblyInvalidArgument Handler and processor arguments depend on Monolog version.
     */
    private function handleLogRecord(array|LogRecord $record): void
    {
        $extra = ['id' => $this->id];
        if ($this->context instanceof ProcessContext) {
            $extra['pid'] = $this->context->getPid();
        }

        if ($record instanceof LogRecord) {
            $record = $record->with(extra: [...$record->extra, ...$extra]);
        } else {
            /** @psalm-suppress InvalidOperand $record is an array for Monolog v1.x and 2.x */
            $record['extra'] = [...($record['extra'] ?? []), ...$extra];
        }

        $handlers = \array_filter(
            $this->logger->getHandlers(),
            fn (MonologHandler $handler) => $handler->isHandling($record),
        );

        if (!$handlers) {
            return;
        }

        foreach ($this->logger->getProcessors() as $processor) {
            try {
                $record = $processor($record);
            } catch (\Throwable $exception) {
                $this->handleLoggerException($exception, $record);
            }
        }

        foreach ($handlers as $handler) {
            try {
                if ($handler->handle($record)) {
                    return; // The handler does not bubble the record to the remaining handlers.
                }
            } catch (\Throwable $exception) {
                $this->handleLoggerException($exception, $record);
            }
        }
    }

    private function handleLoggerException(\Throwable $exception, array|LogRecord $record): void
    {
        $exceptionHandler = $this->logger->getExceptionHandler();
        if (!$exceptionHandler) {
            throw $exception;
        }

        $exceptionHandler($exception, $record);
    }

    /**
     * @param \Throwable|null $reason Reason the worker was closed.
     */
    private function close(?\Throwable $reason = null): void
    {
        $this->socket->close();
        $this->context->close();

        $this->deferredCancellation->cancel($reason);
    }

    public function isShutdownRequested(): bool
    {
        return $this->shutdownRequestedAt !== null;
    }

    public function shutdown(?Cancellation $cancellation = null): void
    {
        $this->shutdownRequestedAt = now();

        try {
            if (!$this->context->isClosed()) {
                try {
                    $this->context->send(null);
                } catch (ChannelException) {
                    // Ignore if the worker has already exited
                }
            }

            try {
                $this->joinFuture->await($cancellation);
            } catch (CancelledException|ContextException) {
                // Worker did not die normally within cancellation window
            }
        } finally {
            $this->close();
        }
    }

    /**
     * @psalm-suppress MissingParamType Type missing for compatibility with old versions of psr/log.
     */
    #[\Override]
    public function log($level, $message, array $context = []): void
    {
        $context['id'] = $this->id;
        if ($this->context instanceof ProcessContext) {
            $context['pid'] = $this->context->getPid();
        }

        $this->logger->log($level, $message, $context);
    }
}
