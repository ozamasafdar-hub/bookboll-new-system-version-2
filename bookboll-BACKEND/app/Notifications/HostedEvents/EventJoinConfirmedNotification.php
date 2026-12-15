<?php

namespace App\Notifications\HostedEvents;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * To the joiner: they are in. One class covers every route to a spot — instant
 * join, the host accepting, and a waitlist promotion — because the only thing
 * that differs is the opening line.
 */
class EventJoinConfirmedNotification extends HostedEventNotification
{
    /** @param 'instant'|'accepted'|'waitlist' $reason how they got in */
    public function __construct($game, public string $reason = 'accepted', public bool $privateInvite = false)
    {
        parent::__construct($game);
    }

    public function toMail($notifiable): MailMessage
    {
        $opening = match ($this->reason) {
            'instant'  => "You're in — your spot at **".$this->title().'** is confirmed.',
            'waitlist' => 'A spot opened up and it went to you — you are now in **'.$this->title().'**.',
            default    => 'The host accepted your request — you are in **'.$this->title().'**.',
        };

        $mail = (new MailMessage)
            ->subject("You're in — ".$this->title())
            ->greeting('Hi '.($notifiable->name ?: 'there').',')
            ->line($opening);

        // Confirmed people are the only ones who get a hidden exact address.
        $mail = $this->details($mail, true);

        if ($this->privateInvite) {
            $mail->line('You joined by private invitation. No payment is required.');
        } elseif ((int) $this->game->payment_model_version === 2) {
            $policy = $this->game->payment_policy ?? [];
            $mail->line('**Paid online:** '.$this->game->currency.' '.number_format((float) ($policy['onlineDue'] ?? 0), 2));
            if (($policy['arrivalDue'] ?? 0) > 0) $mail->line('**Pay the host on arrival:** '.$this->game->currency.' '.number_format((float) $policy['arrivalDue'], 2));
            $mail->line('Your online payment is non-refundable if you cancel or do not attend. If the host or Bookboll cancels the event, your online payment will be refunded.');
        } elseif ((float) $this->game->price_per_person > 0) {
            $mail->line('**To pay:** '.$this->game->currency.' '
                .number_format((float) $this->game->price_per_person, 2).' per person — settle it with the host.');
        }

        return $mail->line("If your plans change, cancel from the {$this->kind()} page so someone on the waitlist can take your spot.");
    }

    public function toArray($notifiable): array
    {
        return parent::toArray($notifiable) + ['reason' => $this->reason];
    }
}
