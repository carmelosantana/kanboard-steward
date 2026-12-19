<?php
namespace Kanboard\Plugin\Steward\Model;

use Kanboard\Core\Base;
use Throwable;

/**
 * The test email (spec §6): sent synchronously through the transport core's EmailJob would use, to the signed-in
 * user's own address only. Callers check the feature and the admin role first.
 */
class TestEmail extends Base
{
    public const COOLDOWN = 30;
    public const METADATA_KEY = 'steward_test_email_at';
    public const SUBJECT = 'Kanboard test email';

    /** @return array{ok:?bool, message:string, ref:?string} ok is null when the transport does not say; ref is null when nothing was sent */
    public function sendToSelf(): array
    {
        $userId = (int) $this->userSession->getId();
        $user = $this->userModel->getById($userId);
        $email = trim((string) ($user['email'] ?? ''));
        if ($email === '') {
            return ['ok' => false, 'message' => t('Add an email address to your profile first'), 'ref' => null];
        }

        $last = (int) $this->userMetadataModel->get($userId, self::METADATA_KEY, 0);
        $now = time();
        $wait = self::COOLDOWN - ($now - $last);
        if ($wait > 0) {
            return ['ok' => false, 'message' => t('Wait %d s before sending another test', $wait), 'ref' => null];
        }
        // Before sending, so a slow or failed send still counts.
        $this->userMetadataModel->save($userId, [self::METADATA_KEY => (string) $now]);

        $transport = (string) $this->helper->mail->getMailTransport();
        $ref = bin2hex(random_bytes(4));
        $ok = null;
        try {
            $client = $this->emailClient->getTransport($transport);
            $client->sendEmail(
                $email,
                (string) ($user['name'] ?: $user['username']),
                self::SUBJECT,
                $this->body(),
                $this->emailClient->getAuthorName(),
                $this->emailClient->getAuthorEmail()
            );
            // Transports log a refused send instead of throwing. Some, like Resend 1.2, also report it.
            $outcome = method_exists($client, 'lastResult') ? $client->lastResult() : null;
            if (is_array($outcome) && is_bool($outcome['ok'] ?? null)) {
                $ok = $outcome['ok'];
            }
            if ($ok === false) {
                $this->logFailure($ref, $transport, self::redactor()->redact(is_string($outcome['error'] ?? null) ? $outcome['error'] : ''));
            }
        } catch (Throwable $e) {
            $ok = false;
            $this->logFailure($ref, $transport, self::describe($e));
        }

        $this->container['stewardAudit']->logInternal('email.test', $userId, null, ['transport' => $transport, 'ok' => $ok, 'ref' => $ref]);

        return [
            'ok' => $ok,
            'message' => match ($ok) {
                true => t('Accepted by %s. Check your inbox', $transport),
                null => t('Handed to %s, which does not report failures. Check your inbox', $transport),
                false => t('The test email failed (ref %s)', $ref),
            },
            'ref' => $ref,
        ];
    }

    private function logFailure(string $ref, string $transport, string $detail): void
    {
        $this->logger->error(sprintf('Steward test email ref %s via %s failed: %s', $ref, $transport, $detail));
    }

    private static function redactor(): Redactor
    {
        return new Redactor([MAIL_SMTP_USERNAME, MAIL_SMTP_PASSWORD]);
    }

    /** The exception chain's messages, credentials (and the configured SMTP login) redacted. */
    private static function describe(Throwable $e): string
    {
        $redactor = self::redactor();
        $parts = [];
        for ($t = $e; $t !== null; $t = $t->getPrevious()) {
            $parts[] = get_class($t).': '.$redactor->redact($t->getMessage());
        }
        return implode(' <- ', $parts);
    }

    private function body(): string
    {
        $branding = $this->container['stewardBranding'];
        $site = $this->container['stewardFeatures']->isEnabled('branding') && $branding->siteName() !== ''
            ? $branding->siteName()
            : 'Kanboard';
        $url = (string) $this->configModel->get('application_url', '');
        $text = $this->helper->text;

        return '<p>'.$text->e(t('This is a test email from %s.', $site)).'</p>'
            .($url !== '' ? '<p>'.$text->e($url).'</p>' : '')
            .'<p>'.$text->e(t('Sent at %s.', $this->helper->dt->datetime(time()))).'</p>';
    }
}
