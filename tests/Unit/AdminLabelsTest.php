<?php

namespace Tests\Unit;

use App\Models\TicketEvent;
use App\Services\Queue\OutboundMonitorService;
use App\Support\AdminLabels;
use PHPUnit\Framework\TestCase;

class AdminLabelsTest extends TestCase
{
    public function test_every_operation_type_the_server_sends_has_a_name(): void
    {
        $sent = array_merge(
            [
                \App\Services\Queue\FreshdeskOutboundService::SYNC_SLA,
                \App\Services\Queue\FreshdeskOutboundService::SYNC_PRIORITY_DUE,
                \App\Services\Queue\FreshdeskOutboundService::ADD_TAG,
                \App\Services\Sla\ReopenLifecycleService::OPERATION_REOPEN,
                \App\Services\Sla\ReopenLifecycleService::OPERATION_FOLLOWUP,
            ],
            \App\Services\Queue\OutboundRetryService::RETRYABLE_COMMANDS
        );

        foreach ($sent as $code) {
            $this->assertNotSame($code, AdminLabels::operation($code), "{$code} has no Vietnamese name");
        }
    }

    public function test_every_event_type_has_a_name(): void
    {
        foreach ([
            TicketEvent::EVENT_TICKET_CREATED, TicketEvent::EVENT_STATUS_CHANGED, TicketEvent::EVENT_PRIORITY_CHANGED,
            TicketEvent::EVENT_GROUP_CHANGED, TicketEvent::EVENT_AGENT_REPLIED, TicketEvent::EVENT_REQUESTER_REPLIED,
            TicketEvent::EVENT_DUE_DATE_CHANGED, TicketEvent::EVENT_TICKET_REOPENED,
        ] as $code) {
            $this->assertNotSame($code, AdminLabels::event($code), "{$code} has no Vietnamese name");
        }
    }

    public function test_an_unknown_code_is_shown_as_it_is(): void
    {
        $this->assertSame('brand_new_type', AdminLabels::operation('brand_new_type'));
        $this->assertSame('brand_new_event', AdminLabels::event('brand_new_event'));
        $this->assertSame('', AdminLabels::operation(null));
    }

    public function test_no_visible_name_has_brackets(): void
    {
        $names = array_merge(
            AdminLabels::OPERATION_TYPES, AdminLabels::OPERATION_STATES, AdminLabels::EVENT_TYPES,
            AdminLabels::EVENT_STATES, AdminLabels::QUEUE_STATES, AdminLabels::ERROR_KINDS
        );

        foreach ($names as $code => $name) {
            $this->assertStringNotContainsString('(', $name, "{$code}: {$name}");
        }
    }

    public function test_the_visible_wording_has_no_english_jargon_left(): void
    {
        $visible = array_merge(
            AdminLabels::OPERATION_TYPES, AdminLabels::OPERATION_STATES, AdminLabels::EVENT_TYPES,
            AdminLabels::EVENT_STATES, AdminLabels::QUEUE_STATES, AdminLabels::ERROR_KINDS
        );

        foreach ($visible as $label) {
            $this->assertDoesNotMatchRegularExpression('/\b(failed|retry|retrying|event|worker|sync)\b/i', preg_replace('/\([a-z_]+\)/', '', $label), "'{$label}' still has English jargon");
        }
    }

    public function test_error_kinds_match_what_the_monitor_classifies(): void
    {
        foreach (['permanent', 'transient', 'unknown'] as $kind) {
            $this->assertArrayHasKey($kind, AdminLabels::ERROR_KINDS);
        }
        $this->assertContains(OutboundMonitorService::kind('status=405'), array_keys(AdminLabels::ERROR_KINDS));
    }
}
