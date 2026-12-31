<?php

declare(strict_types=1);

namespace MulerTech\BlogBundle\Form;

use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Remembers in the session what each creation form has created, so that a double click or a
 * page sent again does not create it twice. An article has nothing else to stop it: its slug,
 * built from the title, would take the next free number.
 */
final readonly class SubmissionLedger
{
    private const string SESSION_KEY = 'mulertech_blog_submissions';

    private const int CAPACITY = 50;

    public function __construct(private SessionInterface $session)
    {
    }

    /**
     * The id of what this very form has already created.
     *
     * @template T
     *
     * @param FormInterface<T> $form
     */
    public function createdId(FormInterface $form): ?int
    {
        return $this->created()[$this->token($form)] ?? null;
    }

    /**
     * @template T
     *
     * @param FormInterface<T> $form
     */
    public function record(FormInterface $form, int $id): void
    {
        if ('' !== $token = $this->token($form)) {
            $this->session->set(self::SESSION_KEY, \array_slice([...$this->created(), $token => $id], -self::CAPACITY, preserve_keys: true));
        }
    }

    /**
     * @template T
     *
     * @param FormInterface<T> $form
     */
    private function token(FormInterface $form): string
    {
        $token = $form->get(SubmissionTokenType::FIELD)->getData();

        return \is_string($token) ? $token : '';
    }

    /**
     * @return array<string, int>
     */
    private function created(): array
    {
        /** @var array<string, int> $created */
        $created = $this->session->get(self::SESSION_KEY, []);

        return $created;
    }
}
