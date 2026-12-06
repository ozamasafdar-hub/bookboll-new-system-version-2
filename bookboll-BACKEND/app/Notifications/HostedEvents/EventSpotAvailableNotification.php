<?php

namespace App\Notifications\HostedEvents;

use Illuminate\Notifications\Messages\MailMessage;

class EventSpotAvailableNotification extends HostedEventNotification
{
    public function toMail($notifiable): MailMessage
    {
        return $this->details((new MailMessage)
            ->subject('A spot is available — '.$this->title())
            ->greeting('Hi '.($notifiable->name ?: 'there').',')
            ->line('A spot opened in **'.$this->title().'**. It is held for you for 30 minutes.')
            ->line('Open the game and complete payment to confirm your spot. No payment has been taken yet.'));
    }
}
