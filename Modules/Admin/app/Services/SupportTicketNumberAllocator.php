<?php

namespace Modules\Admin\Services;

use LogicException;
use Modules\Admin\Exceptions\SupportTicketNumberLockTimeout;
use Modules\Admin\Models\SupportTicket;
use PDO;
use PDOException;
use RuntimeException;

class SupportTicketNumberAllocator
{
    public function create(array $attributes): SupportTicket
    {
        $ticket = new SupportTicket;
        $connection = $ticket->getConnection();

        if ($connection->getDriverName() === 'sqlite') {
            $highest = $ticket->newQueryWithoutScopes()
                ->where('public_id', 'like', 'TCK-%')
                ->pluck('public_id')
                ->map(fn ($id) => preg_match('/^TCK-([0-9]{3,12})$/', (string) $id, $m) ? (int) $m[1] : 0)
                ->max() ?? 0;
            $ticket->fill($attributes);
            $ticket->public_id = 'TCK-'.str_pad((string) ((int) $highest + 1), 3, '0', STR_PAD_LEFT);
            $ticket->save();

            return $ticket;
        }

        // The lock must outlive the transaction that makes the new number visible.
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Support ticket allocation requires its own transaction.');
        }

        $lockName = hash('sha256', $connection->getDatabaseName().':asab_support_tickets');
        $lockOwner = null;

        try {
            return $connection->transaction(function () use ($connection, $ticket, $attributes, $lockName, &$lockOwner) {
                $pdo = $connection->getPdo();
                $lock = $pdo->prepare('SELECT GET_LOCK(?, 10)');
                $lock->execute([$lockName]);
                $acquired = $lock->fetchColumn();
                if ((string) $acquired === '0') {
                    throw new SupportTicketNumberLockTimeout('Could not acquire the support ticket number lock.');
                }
                if ((int) $acquired !== 1) {
                    throw new RuntimeException('Could not acquire the support ticket number lock.');
                }
                $lockOwner = $pdo;

                $highest = $ticket->newQueryWithoutScopes()
                    ->whereRaw("public_id REGEXP '^TCK-[0-9]{3,12}$'")
                    ->selectRaw('MAX(CAST(SUBSTRING(public_id, 5) AS UNSIGNED)) AS highest')
                    ->toBase()
                    ->first()->highest;
                $next = (int) $highest + 1;
                if ($next > 999999999999) {
                    throw new RuntimeException('Support ticket number range exhausted.');
                }

                $ticket->fill($attributes);
                $ticket->public_id = 'TCK-'.str_pad((string) $next, 3, '0', STR_PAD_LEFT);
                $ticket->save();

                return $ticket;
            });
        } finally {
            if ($lockOwner instanceof PDO) {
                try {
                    $release = $lockOwner->prepare('SELECT RELEASE_LOCK(?)');
                    $release->execute([$lockName]);
                } catch (PDOException $error) {
                    // A lost session releases its locks. Keep the outcome of the write.
                    report($error);
                }
            }
        }
    }
}
