<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Notification de vérification d'adresse email.
 *
 * Le lien pointe vers l'API (route signée `verification.verify`) : le clic
 * peut donc être effectué depuis n'importe quel appareil, sans jeton Bearer.
 * Le contrôleur marque l'adresse comme vérifiée puis redirige vers le frontend.
 */
class VerifyEmailNotification extends Notification
{
    use Queueable;

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $notifiable->getKey(),
                'hash' => sha1($notifiable->getEmailForVerification()),
            ],
        );

        $greeting = $notifiable->name
            ? 'Bonjour '.$notifiable->name.' !'
            : 'Bonjour !';

        return (new MailMessage)
            ->subject('Confirmez votre adresse email')
            ->greeting($greeting)
            ->line('Merci de votre inscription sur Fin-Track.')
            ->line('Pour activer votre compte, confirmez votre adresse email en cliquant sur le bouton ci-dessous.')
            ->action('Vérifier mon adresse email', $url)
            ->line('Ce lien expirera dans 60 minutes.')
            ->line("Si vous n'êtes pas à l'origine de cette inscription, ignorez simplement cet email.")
            ->salutation("Cordialement,\nL'équipe Fin-Track");
    }
}
