<?php
namespace App\Notifications\HostedEvents;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;
class GameInvitationNotification extends Notification {
    public function __construct(public string $host, public string $game, public string $url, public string $code = '', public string $sport = '') {}
    public function via($notifiable): array { return ['mail']; }
    public function toMail($notifiable): MailMessage {
        return (new MailMessage)->subject($this->host.' invited you to '.$this->game)
            ->line($this->host.' added you to '.$this->game.'. Your place is confirmed and no payment is required.')
            ->line('Sport: '.$this->sport.' · Free invitation code: '.$this->code)
            ->line('Sign in or create your profile to see your game and connect with the players.')
            ->action('View your invitation',$this->url);
    }
}
