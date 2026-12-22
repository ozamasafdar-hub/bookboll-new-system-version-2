<?php

namespace App\Services;

use App\Notifications\{BookingCancelledUserNotification, BookingConfirmedUserNotification, BookingUpdatedUserNotification};
use App\Support\BookingDate;
use Illuminate\Notifications\Channels\MailChannel;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class NotificationTransport
{
    /** Acceptance is not proof of inbox delivery. Never retry an ambiguous handoff. */
    public function send(object $row, array $context): string
    {
        if (config('preview.enabled') || config('preview.workspace')) return 'preview';
        try {
            if (isset($context['service'])) {
                $sender = app(MarketingMailService::class)->senderFor(null,false);
                if (isset($sender['error'])) return 'failed';
                $sent = $sender['mailer']->raw($context['body'],function ($mail) use ($sender,$context) {
                    $mail->to($context['to'])->from($sender['from_email'],$sender['from_name'])->subject($context['subject']);
                });
                return $sent ? 'accepted' : 'uncertain';
            }
            if (isset($context['payout'])) {
                $sender = app(MarketingMailService::class)->senderFor(null,false);
                if (isset($sender['error'])) return 'failed';
                $sent = $sender['mailer']->raw($context['body'],function ($m) use ($sender,$context) {
                    $m->to($context['recipient']->email)->from($sender['from_email'],$sender['from_name'])->subject($context['subject']);
                    if ($context['pdf']) $m->attachData($context['pdf'],'payout-summary.pdf',['mime'=>'application/pdf']);
                });
                return $sent ? 'accepted' : 'uncertain';
            }
            if (isset($context['doc'])) {
                return app(DocumentDelivery::class)->send($context['doc'],false,$context['bundle']) ? 'accepted' : 'uncertain';
            }
            $b = $context['b'];
            $user = $context['recipient'];
            if ($row->channel === 'email' && $row->audience === 'client' && $row->event !== 'booking_reminder') {
                $notice = match ($row->event) {
                    'booking_confirmation'=>new BookingConfirmedUserNotification($b),
                    'booking_cancelled'=>new BookingCancelledUserNotification($b,$row->revision==='declined'),
                    'booking_changed'=>new BookingUpdatedUserNotification($b),
                };
                return app(MailChannel::class)->send($user,$notice) ? 'accepted' : 'uncertain';
            }
            [$subject,$body,$link] = $this->message($row,$context);
            if ($row->channel === 'whatsapp') {
                $wa = app(WhatsappService::class);
                return $wa->deliverServiceNotice($user->phone, $body, $link);
            }
            $mail = app(MarketingMailService::class);
            $owner = $context['business']?->owner_id;
            $sender = $mail->senderFor($mail->usesOwnSenderForAutomated($owner) ? $owner : null, false);
            if (isset($sender['error'])) return 'failed';
            $sent = $sender['mailer']->raw($body.($link ? "\n\n".$link : ''), function ($m) use ($sender,$subject,$user) {
                $m->to($user->email)->from($sender['from_email'],$sender['from_name'])->subject($subject);
                if (!empty($sender['reply_to'])) $m->replyTo($sender['reply_to']);
            });
            return $sent ? 'accepted' : 'uncertain';
        } catch (TransportExceptionInterface $e) {
            // Only a definite SMTP rejection can establish that nothing was accepted.
            return match (true) {
                $e->getCode() >= 400 && $e->getCode() < 500 => 'retry',
                $e->getCode() >= 500 && $e->getCode() < 600 => 'failed',
                default => 'uncertain',
            };
        }
    }

    private function message(object $row, array $c): array
    {
        $b = $c['b'];
        $payment = $c['payment'];
        $title = NotificationOutbox::EVENTS[$row->event];
        $link = $row->audience === 'client' ? rtrim(config('app.frontend_url'),'/').'/my-bookings?booking='.$b->id : '';
        $template = $c['settings']['events'][$row->event][$row->audience][$row->channel] ?? [];
        $vars = [
            'business_name'=>$c['business']?->name ?? $b->venue->name, 'venue'=>$b->venue->name,
            'venue_address'=>$b->venue->address, 'listing'=>$b->listing->name, 'booking_code'=>$b->booking_id ?? $b->id,
            'date'=>BookingDate::labelOrUnknown($b->date), 'start_time'=>BookingDate::time($b->start_time),
            'end_time'=>BookingDate::time($b->end_time), 'customer_name'=>$b->user->name,
            'customer_first_name'=>explode(' ',trim($b->user->name ?? ''))[0], 'players'=>$b->players,
            'currency'=>$payment?->currency ?? $b->currency, 'amount'=>$payment?->amount ?? $b->total_price,
            'payment_method'=>$payment?->method ?? $b->payment_method, 'balance_due'=>$b->due_amount,
            'deposit_amount'=>$b->payments()->where('status','paid')->where('type','deposit')->sum('amount'),
            'booking_link'=>$link, 'cancel_link'=>$link,
        ];
        $render = function (string $text) use ($vars) {
            $text = preg_replace('~(?:https?://|www\.)\S+~i','',$text);
            return trim(preg_replace_callback('/\[([a-z_]+)\]/',fn ($m)=>(string)($vars[$m[1]] ?? ''),$text));
        };
        $subject = $title.' · '.$vars['booking_code'];
        $body = $render($template['body'] ?? '');
        if ($body === '') $body = $render($title."\n[listing] · [venue]\n[date] · [start_time] – [end_time]\n[booking_code]");
        if ($row->event==='booking_reminder' && $b->due_amount>0) {
            $body .= "\nBalance due · ".$b->currency.' '.number_format($b->due_amount,\App\Support\Money::exponent($b->currency));
        }
        if ($row->audience === 'client' && in_array($row->event, ['booking_confirmation','booking_changed','booking_reminder'], true)) {
            $body .= "\n".\App\Support\CustomerServiceTerms::booking($b);
        }
        if ($payment) $body .= "\n".$vars['currency'].' '.$payment->amount;
        if ($link && str_contains($body,$link)) $link = '';
        return [$subject,$body,$link];
    }
}
