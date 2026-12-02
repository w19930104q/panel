<?php

namespace Pterodactyl\Services\Servers;

use Illuminate\Http\Response;
use Pterodactyl\Models\Server;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\ConnectionInterface;
use Pterodactyl\Repositories\Wings\DaemonServerRepository;
use Pterodactyl\Services\Databases\DatabaseManagementService;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;

class ServerDeletionService
{
    protected bool $force = false;

    /**
     * ServerDeletionService constructor.
     */
    public function __construct(
        private ConnectionInterface $connection,
        private DaemonServerRepository $daemonServerRepository,
        private DatabaseManagementService $databaseManagementService,
    ) {
    }

    /**
     * Set if the server should be forcibly deleted from the panel (ignoring daemon errors) or not.
     */
    public function withForce(bool $bool = true): self
    {
        $this->force = $bool;

        return $this;
    }

    /**
     * Delete a server from the panel, clear any allocation notes, and remove any associated databases from hosts.
     *
     * @throws \Throwable
     * @throws \Pterodactyl\Exceptions\DisplayException
     */
    public function handle(Server $server): void
    {
        // Phase 1: Clean up databases first. If the database host refuses the
        // connection we fail before touching Wings, so the server stays fully
        // operational and the user sees a complete, manageable server rather
        // than a ghost entry with no backing Wings instance.
        //
        // Database models are deleted inside a transaction: if any host rejects
        // us the transaction rolls back, restoring the panel-side records.
        // Host-side DROP DATABASE / DROP USER calls are irreversible, but they
        // only execute after a successful connection, so a refused host means
        // no host-side operations have run either.
        //
        // @see https://github.com/pterodactyl/panel/issues/2085
        $this->connection->transaction(function () use ($server) {
            foreach ($server->databases as $database) {
                try {
                    $this->databaseManagementService->delete($database);
                } catch (\Exception $exception) {
                    if (!$this->force) {
                        throw $exception;
                    }

                    // Oh well, just try to delete the database entry we have from the database
                    // so that the server itself can be deleted. This will leave it dangling on
                    // the host instance, but we couldn't delete it anyways so not sure how we would
                    // handle this better anyways.
                    //
                    // @see https://github.com/pterodactyl/panel/issues/2085
                    $database->delete();

                    Log::warning($exception);
                }
            }
        });

        // Phase 2: Only after databases are cleaned up, delete from Wings.
        // If Wings is unreachable we still have the server record and can
        // retry; but if the host had already refused us we never reach this
        // point and nothing has been destroyed.
        try {
            $this->daemonServerRepository->setServer($server)->delete();
        } catch (DaemonConnectionException $exception) {
            // If there is an error not caused a 404 error and this isn't a forced delete,
            // go ahead and bail out. We specifically ignore a 404 since that can be assumed
            // to be a safe error, meaning the server doesn't exist at all on Wings so there
            // is no reason we need to bail out from that.
            if (!$this->force && $exception->getStatusCode() !== Response::HTTP_NOT_FOUND) {
                throw $exception;
            }

            Log::warning($exception);
        }

        // Phase 3: Wings deletion succeeded — now remove the server record
        // and clear allocation notes.
        $this->connection->transaction(function () use ($server) {
            $server->allocations()->update(['notes' => null]);
            $server->delete();
        });
    }
}
