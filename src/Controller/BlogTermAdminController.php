<?php

declare(strict_types=1);

namespace MulerTech\BlogBundle\Controller;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use MulerTech\BlogBundle\Entity\AbstractBlogCategory;
use MulerTech\BlogBundle\Entity\AbstractBlogTerm;
use MulerTech\BlogBundle\Form\SubmissionLedger;
use MulerTech\BlogBundle\Form\SubmissionTokenType;
use MulerTech\BlogBundle\Repository\BlogPostRepository;
use MulerTech\BlogBundle\Repository\BlogTermRepository;
use MulerTech\BlogBundle\Routing\RouteId;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The administration of the categories, or of the tags: one service for each, `$kind`
 * telling which. On a site that does not name the class, every page answers 404 and says
 * which key to set.
 */
final readonly class BlogTermAdminController
{
    use ActionTokenTrait;

    /**
     * That of the column: a letter such as `ß` takes two in a slug, so a name that fits its
     * own column can yield a longer one.
     */
    private const int SLUG_LENGTH = 255;

    /**
     * @param 'category'|'tag' $kind
     * @param class-string     $formType
     * @param list<string>     $locales
     */
    public function __construct(
        private BlogTermRepository $terms,
        private BlogPostRepository $posts,
        private string $kind,
        private string $formType,
        private EntityManagerInterface $entityManager,
        private FormFactoryInterface $formFactory,
        private Environment $twig,
        private UrlGeneratorInterface $urlGenerator,
        private AuthorizationCheckerInterface $authorizationChecker,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private TranslatorInterface $translator,
        private array $locales,
        private string $adminLayout,
        private string $adminRole,
    ) {
    }

    public function index(): Response
    {
        $this->denyUnlessAvailable();
        $terms = $this->terms->findAll();

        $rows = array_map(
            fn (AbstractBlogTerm $term): array => ['term' => $term, 'count' => $this->posts->countFiledUnder($term)],
            $terms,
        );

        return $this->render('terms', [
            'rows' => $rows,
            'groups' => $this->isMultilingual() ? $this->terms->findGroups($terms) : [],
        ]);
    }

    public function new(Request $request): Response
    {
        $this->denyUnlessAvailable();
        $term = new ($this->terms->getClass())();

        if (1 === \count($this->locales)) {
            $term->setLocale($this->locales[0]);
        }

        $original = $this->startTranslation($request, $term);
        $form = $this->form($term, $request, $original);
        $ledger = new SubmissionLedger($request->getSession());
        $createdId = $form->isSubmitted() ? $ledger->createdId($form) : null;

        if (null !== $createdId && null !== $this->terms->find($createdId)) {
            $this->flash($request, 'error', 'admin.flash.already_recorded');

            return $this->redirectToIndex();
        }

        if ($form->isSubmitted() && $form->isValid() && $this->assignSlug($form, $term) && $this->joinTranslationGroup($form, $term) && $this->save($form, $term)) {
            $ledger->record($form, (int) $term->getId());
            $this->flash($request, 'success', 'admin.terms.flash.created', ['%name%' => $term->getName()]);

            return $this->redirectToIndex();
        }

        return $this->render('term_edit', ['term' => null, 'form' => $form->createView()], $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function edit(Request $request, int $id): Response
    {
        $this->denyUnlessAvailable();
        $term = $this->term($id);
        $form = $this->form($term, $request, $this->isMultilingual() ? ($this->terms->findVersions($term)[0] ?? null) : null);

        if ($form->isSubmitted() && $form->isValid() && $this->assignSlug($form, $term) && $this->joinTranslationGroup($form, $term) && $this->save($form, $term)) {
            $this->flash($request, 'success', 'admin.terms.flash.updated', ['%name%' => $term->getName()]);

            return $this->redirectToIndex();
        }

        return $this->render('term_edit', ['term' => $term, 'form' => $form->createView()], $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /**
     * A tag leaves its articles when deleted. A category still holding articles is kept:
     * deleting it would leave them without one, which the site may not allow.
     */
    public function delete(Request $request, int $id): Response
    {
        $this->denyUnlessAvailable();
        $term = $this->term($id);

        if (!$this->acceptsActionToken($request, 'mulertech_blog_'.$this->kind.'_delete_'.$id)) {
            return $this->redirectToIndex();
        }

        $count = $this->posts->countFiledUnder($term);

        if ($term instanceof AbstractBlogCategory && $count > 0) {
            $this->flash($request, 'error', 'admin.terms.flash.category_in_use', ['%name%' => $term->getName(), '%count%' => (string) $count]);

            return $this->redirectToIndex();
        }

        $this->entityManager->remove($term);
        $this->entityManager->flush();
        $this->flash($request, 'success', 'admin.terms.flash.deleted', ['%name%' => $term->getName()]);

        return $this->redirectToIndex();
    }

    /**
     * `?translation_of=<id>&locale=<locale>`, from the "Translate into" links of the list.
     */
    private function startTranslation(Request $request, AbstractBlogTerm $term): ?AbstractBlogTerm
    {
        $id = $request->query->getString('translation_of');

        if (!$this->isMultilingual() || '' === $id) {
            return null;
        }

        $original = null !== ($originalId = RouteId::parse($id)) ? $this->terms->find($originalId) : null;

        if (null === $original) {
            throw new NotFoundHttpException(sprintf('No %s %s to translate.', $this->kind, $id));
        }

        $locale = $request->query->getString('locale');

        if (\in_array($locale, $this->locales, true)) {
            $term->setLocale($locale);
        }

        $term->setTranslationOf($original);

        return $original;
    }

    /**
     * @return FormInterface<AbstractBlogTerm>
     */
    private function form(AbstractBlogTerm $term, Request $request, ?AbstractBlogTerm $translationOf = null): FormInterface
    {
        $candidates = $this->isMultilingual()
            ? array_values(array_filter($this->terms->findAll(), static fn (AbstractBlogTerm $candidate): bool => $candidate !== $term))
            : null;

        /** @var FormInterface<AbstractBlogTerm> $form */
        $form = $this->formFactory->create($this->formType, $term, [
            'locales' => $this->locales,
            'translation_candidates' => $candidates,
            'translation_of' => $translationOf,
        ]);

        if (null === $term->getId()) {
            $form->add(SubmissionTokenType::FIELD, SubmissionTokenType::class);
        }

        $form->handleRequest($request);

        return $form;
    }

    /**
     * A blank slug is built from the name; either way it must be free in the term's
     * language.
     *
     * @param FormInterface<AbstractBlogTerm> $form
     */
    private function assignSlug(FormInterface $form, AbstractBlogTerm $term): bool
    {
        $typed = $form->get('slug')->getData();
        $slug = \is_string($typed) && '' !== $typed ? $typed : new AsciiSlugger()->slug($term->getName())->lower()->truncate(self::SLUG_LENGTH)->trim('-')->toString();

        if ('' === $slug) {
            $form->get('name')->addError(new FormError($this->translator->trans('mulertech_blog.slug.format', [], 'validators')));

            return false;
        }

        $term->setSlug($slug);

        return !$this->refuseTakenSlug($form, $term);
    }

    /**
     * @param FormInterface<AbstractBlogTerm> $form
     */
    private function refuseTakenSlug(FormInterface $form, AbstractBlogTerm $term): bool
    {
        if (!$this->terms->isSlugTaken($term->getSlug(), $term->getLocale(), $term->getId())) {
            return false;
        }

        $field = $term->getSlug() === $form->get('slug')->getData() ? 'slug' : 'name';
        $form->get($field)->addError(new FormError($this->translator->trans('mulertech_blog.term.slug_taken', ['%slug%' => $term->getSlug()], 'validators')));

        return true;
    }

    /**
     * Another request may take the slug once this one has found it free: the database then
     * refuses this one, and the form comes back. A constraint of the site's own is not a
     * taken slug, and stays an error.
     *
     * @param FormInterface<AbstractBlogTerm> $form
     */
    private function save(FormInterface $form, AbstractBlogTerm $term): bool
    {
        try {
            $this->entityManager->persist($term);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            return $this->refuseTakenSlug($form, $term) ? false : throw $exception;
        }

        return true;
    }

    /**
     * Joins the group of the term chosen as the original, or leaves the group when none is,
     * the language chosen being free in it.
     *
     * @param FormInterface<AbstractBlogTerm> $form
     */
    private function joinTranslationGroup(FormInterface $form, AbstractBlogTerm $term): bool
    {
        if (!$form->has('translationOf')) {
            return true;
        }

        $field = $form->get('translationOf');
        $original = $field->getData();
        \assert(null === $original || $original instanceof AbstractBlogTerm);

        if (null !== $original && $original->getLocale() === $term->getLocale()) {
            $field->addError(new FormError($this->translator->trans('mulertech_blog.term.translation_same_locale', ['%name%' => $original->getName(), '%locale%' => $term->getLocale()], 'validators')));

            return false;
        }

        $term->setTranslationOf($original);
        $existing = $this->terms->findVersion($term->getTranslationGroup(), $term->getLocale(), $term->getId());

        if (null !== $existing) {
            $field->addError(new FormError($this->translator->trans('mulertech_blog.term.translation_taken', ['%name%' => $existing->getName(), '%locale%' => $term->getLocale()], 'validators')));

            return false;
        }

        return true;
    }

    private function isMultilingual(): bool
    {
        return \count($this->locales) > 1;
    }

    private function term(int $id): AbstractBlogTerm
    {
        return $this->terms->find($id) ?? throw new NotFoundHttpException(sprintf('No %s %d.', $this->kind, $id));
    }

    private function denyUnlessAvailable(): void
    {
        if (!$this->authorizationChecker->isGranted($this->adminRole)) {
            throw new AccessDeniedException(sprintf('The blog administration requires %s.', $this->adminRole));
        }

        if (!$this->terms->isEnabled()) {
            throw new NotFoundHttpException(sprintf('The blog has no %s: set mulertech_blog.%s_class to enable them.', 'category' === $this->kind ? 'categories' : 'tags', $this->kind));
        }
    }

    private function redirectToIndex(): RedirectResponse
    {
        return new RedirectResponse($this->urlGenerator->generate('mulertech_blog_admin_'.$this->kind.'_index'));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function render(string $template, array $parameters, int $status = Response::HTTP_OK): Response
    {
        return new Response($this->twig->render('@MulerTechBlog/admin/'.$template.'.html.twig', [
            'layout' => $this->adminLayout,
            'locales' => $this->locales,
            'kind' => $this->kind,
            ...$parameters,
        ]), $status);
    }
}
