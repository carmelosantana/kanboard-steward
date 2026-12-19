<?php
namespace Kanboard\Plugin\Steward\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Steward\Model\FeatureGate;
use Kanboard\Plugin\Steward\Model\TestEmail;

/**
 * Settings → Email and Settings → Steward: "Send test email" (spec §6, Decisions 10 and 19). TestEmail does the work;
 * the access and CSRF checks are here.
 */
class StewardTestEmailController extends BaseController
{
    public function send(): void
    {
        $result = $this->sendTestEmail();
        if ($result === null) {
            return;
        }
        if ($result['ok']) {
            $this->flash->success($result['message']);
        } else {
            $this->flash->failure($result['message']);
        }
        $this->redirectBack();
    }

    public function sendJson(): void
    {
        $result = $this->sendTestEmail();
        if ($result !== null) {
            $this->response->json($result);
        }
    }

    /** @return array{ok: bool, message: string}|null Null when the feature is off and a 404 was sent. */
    private function sendTestEmail(): ?array
    {
        if (! $this->featureOn()) {
            return null;
        }
        if (! $this->userSession->isAdmin() || ! $this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        // The settings kit can test again from the same page. Core Email still submits a single-use token.
        $csrf = $this->request->getRawValue('csrf_token');
        if (! is_string($csrf) || (! $this->token->validateReusableCSRFToken($csrf) && ! $this->token->validateCSRFToken($csrf))) {
            throw new AccessForbiddenException();
        }

        $result = (new TestEmail($this->container))->sendToSelf();
        // The page shows two states. A transport that reports nothing is not a failure; the message says it is unknown.
        return ['ok' => $result['ok'] !== false, 'message' => $result['message']];
    }

    /** Back to core's Settings → Email when the button there asked for it, else Settings → Steward. */
    private function redirectBack(): void
    {
        $url = $this->request->getStringParam('redirect') === 'email'
            ? $this->helper->url->to('ConfigController', 'email')
            : $this->helper->url->to('StewardSettingsController', 'show', ['plugin' => 'Steward']);
        $this->response->redirect($url);
    }

    /** Repeats FeatureGate's check (spec §1, defence in depth): with the feature off, the gate's fixed 404. */
    private function featureOn(): bool
    {
        if ($this->container['stewardFeatures']->isEnabled('test_email')) {
            return true;
        }
        $this->response->html(FeatureGate::NOT_FOUND_BODY, 404);
        return false;
    }
}
