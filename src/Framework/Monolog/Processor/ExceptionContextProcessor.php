<?php

declare(strict_types=1);

namespace Msstc4Symfony\LoggerBundle\Framework\Monolog\Processor;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Msstc4Symfony\LoggerBundle\Application\Exception\ContextAwareExceptionInterface;
use Override;
use Throwable;

/**
 * @internal
 */
final class ExceptionContextProcessor implements ProcessorInterface
{
    #[Override]
    public function __invoke(LogRecord $record): LogRecord
    {
        if (!isset($record->context['exception'])) {
            return $record;
        }

        $originalException = $record->context['exception'];

        if (!$originalException instanceof Throwable) {
            return $record;
        }

        foreach ($this->prepareException($originalException) as $exception) {
            if ($exception instanceof ContextAwareExceptionInterface) {
                $data = [
                    'context' => array_merge($record->context, $exception->getContext()),
                ];
                $record = $record->with(...$data);
            }
        }

        return $record;
    }

    /**
     * @return array<int, Throwable> keyed by spl_object_id()
     */
    private function prepareException(Throwable $exception): array
    {
        $exceptions = [];

        do {
            // prevents infinite recursion with chained objects
            if (isset($exceptions[spl_object_id($exception)])) {
                return $exceptions;
            }
            $exceptions[spl_object_id($exception)] = $exception;
            $exception = $exception->getPrevious();
        } while ($exception instanceof Throwable);

        return $exceptions;
    }
}
