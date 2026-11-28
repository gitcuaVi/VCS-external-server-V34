<?php

namespace App\Services\Sla;

use App\Models\Ticket;
use App\Models\TicketEvent;

class RequesterRepliedHandler
{
    public function __construct(
        protected TimelineService $timelineService
    ) {
    }

    public function handle(int $ticketId, array $ticketData, TicketEvent $event): void
    {
        $ticket = Ticket::where('ticket_id', $ticketId)->firstOrFail();
        $eventData = $event->event_data ?? [];
        $conversation = $eventData['conversation_data'] ?? [];
        $occurredAt = $event->occurredAt();
        $actorId = $conversation['actor_id'] ?? null;

        $this->timelineService->appendTicketEventLog(
            $ticket,
            'ct',
            'rep',
            $occurredAt->utc()->format('Y-m-d\TH:i:s\Z'),
            $actorId ? (string) $actorId : null,
            $event
        );

        // Release 2 (BRD V.7/V.8): a reply on a Resolved/Closed ticket reopens
        // it or creates a follow-up ticket. Off (Release 1): timeline only.
        app(ReopenLifecycleService::class)->handleRequesterReply($ticket, $event);
    }
}
