<?php

namespace JeffersonGoncalves\HelpDesk\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use JeffersonGoncalves\HelpDesk\Mail\AddressList;
use JeffersonGoncalves\HelpDesk\Mail\ChannelResolver;
use JeffersonGoncalves\HelpDesk\Mail\Drivers\ResendDriver;
use JeffersonGoncalves\HelpDesk\Mail\EmailParser;
use JeffersonGoncalves\HelpDesk\Services\InboundEmailService;

class ResendWebhookController extends Controller
{
    public function __construct(
        protected InboundEmailService $inboundEmailService,
        protected EmailParser $emailParser,
        protected ResendDriver $resendDriver,
        protected ChannelResolver $channelResolver,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->all();

        // Only process email.received events
        if (($payload['type'] ?? null) !== 'email.received') {
            return response()->json(['status' => 'ignored']);
        }

        $parsed = $this->resendDriver->parseWebhookPayload($payload);

        // The webhook carries no text. Record the arrival and fetch the text in
        // a queued job, so a failed fetch leaves something to retry.
        if ($parsed['email_id'] && config('help-desk.email.inbound.resend.api_key')) {
            $this->inboundEmailService->recordArrival('resend', $parsed);

            return response()->json(['status' => 'ok']);
        }

        $parsedEmail = $this->emailParser->parse($parsed);
        $channel = $this->channelResolver->resolve(
            AddressList::parse([$parsed['to_addresses'], $parsed['cc_addresses'], $parsed['received_for']]),
            'resend',
        );

        $this->inboundEmailService->store([
            'email_channel_id' => $channel?->id,
            'message_id' => $parsedEmail['message_id'],
            'in_reply_to' => $parsedEmail['in_reply_to'],
            'references' => $parsedEmail['references'],
            'from_address' => $parsedEmail['from_address'],
            'from_name' => $parsedEmail['from_name'],
            'to_addresses' => $parsedEmail['to_addresses'],
            'cc_addresses' => $parsedEmail['cc_addresses'],
            'subject' => $parsedEmail['subject'],
            'text_body' => $parsedEmail['text_body'],
            'html_body' => $parsedEmail['html_body'],
            'raw_payload' => config('help-desk.email.inbound.store_raw_payload') ? json_encode($payload) : null,
            'status' => 'pending',
        ]);

        return response()->json(['status' => 'ok']);
    }
}
