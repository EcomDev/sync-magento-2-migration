<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Log;

final class MemoryLogger implements Logger
{
    /** @var list<array{level: string, message: string}> */
    private array $records = [];

    public function info(string $message): void
    {
        $this->records[] = ['level' => 'info', 'message' => $message];
    }

    public function warning(string $message): void
    {
        $this->records[] = ['level' => 'warning', 'message' => $message];
    }

    public function error(string $message): void
    {
        $this->records[] = ['level' => 'error', 'message' => $message];
    }

    /**
     * @return list<string>
     */
    public function messages(?string $level = null): array
    {
        $result = [];
        foreach ($this->records as $record) {
            if ($level === null || $record['level'] === $level) {
                $result[] = $record['message'];
            }
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->messages('warning');
    }

    /**
     * @return list<array{level: string, message: string}>
     */
    public function records(): array
    {
        return $this->records;
    }
}
