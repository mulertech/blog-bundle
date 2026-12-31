<?php

declare(strict_types=1);

namespace MulerTech\BlogBundle\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The token of an action button, and the messages telling what became of the action.
 *
 * @property CsrfTokenManagerInterface $csrfTokenManager
 * @property TranslatorInterface       $translator
 */
trait ActionTokenTrait
{
    /**
     * A refusal is explained on the page the caller goes back to, rather than answered by a
     * bare 403: the session of an editor who left the page open has simply expired.
     */
    private function acceptsActionToken(Request $request, string $id): bool
    {
        if ($this->csrfTokenManager->isTokenValid(new CsrfToken($id, $request->request->getString('_token')))) {
            return true;
        }

        // PHP drops every field of a request above `post_max_size`, the token included.
        $dropped = 0 < (int) $request->headers->get('Content-Length') && 0 === $request->request->count() && 0 === $request->files->count();
        $this->flash($request, 'error', $dropped ? 'admin.flash.request_too_large' : 'admin.flash.expired');

        return false;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function flash(Request $request, string $type, string $message, array $parameters = []): void
    {
        $session = $request->getSession();

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $this->translator->trans($message, $parameters, 'MulerTechBlogBundle'));
        }
    }
}
