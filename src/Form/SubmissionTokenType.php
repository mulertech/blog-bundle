<?php

declare(strict_types=1);

namespace MulerTech\BlogBundle\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Identifies one display of a creation form, so that sending it twice is recognised (see
 * SubmissionLedger).
 */
final class SubmissionTokenType extends AbstractType
{
    public const string FIELD = 'submission';

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'mapped' => false,
            'data' => static fn (Options $options): string => bin2hex(random_bytes(16)),
            'constraints' => [new Assert\Regex('/^[0-9a-f]{32}$/D')],
        ]);
    }

    public function getParent(): string
    {
        return HiddenType::class;
    }
}
