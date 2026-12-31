<?php

declare(strict_types=1);

namespace MulerTech\BlogBundle\Controller;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use MulerTech\BlogBundle\Entity\AbstractBlogPost;
use MulerTech\BlogBundle\Exception\ImageUnreadable;
use MulerTech\BlogBundle\Form\SubmissionLedger;
use MulerTech\BlogBundle\Form\SubmissionTokenType;
use MulerTech\BlogBundle\Repository\BlogPostRepository;
use MulerTech\BlogBundle\Repository\BlogTermRepository;
use MulerTech\BlogBundle\Routing\RouteId;
use MulerTech\BlogBundle\Service\BlogMediaManager;
use MulerTech\BlogBundle\Service\BlogPostPublisher;
use MulerTech\BlogBundle\Service\SlugGenerator;
use MulerTech\FileBundle\Exception\FileRejected;
use MulerTech\FileBundle\Model\FileInterface;
use MulerTech\FileBundle\Service\FileManagerInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The administration of the articles.
 *
 * Every action checks the configured role itself rather than trusting the site's firewall
 * alone: an admin prefix left out of `access_control` would otherwise open the blog's
 * administration to anyone.
 */
final readonly class BlogAdminController
{
    use ActionTokenTrait;

    /**
     * @param class-string<AbstractBlogPost> $postClass
     * @param class-string                   $postFormType
     * @param list<string>                   $locales
     */
    public function __construct(
        private BlogPostRepository $repository,
        private BlogTermRepository $categories,
        private BlogTermRepository $tags,
        private EntityManagerInterface $entityManager,
        private BlogMediaManager $mediaManager,
        private BlogPostPublisher $publisher,
        private SlugGenerator $slugGenerator,
        private FileManagerInterface $fileManager,
        private FormFactoryInterface $formFactory,
        private Environment $twig,
        private UrlGeneratorInterface $urlGenerator,
        private AuthorizationCheckerInterface $authorizationChecker,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private TranslatorInterface $translator,
        private string $postClass,
        private string $postFormType,
        private array $locales,
        private string $adminLayout,
        private string $adminRole,
        private bool $excerpt = true,
        private bool $aiLabel = true,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->denyUnlessAdmin();
        $typed = $request->query->getString('page', '1');
        $number = RouteId::parse($typed);

        if (null === $number) {
            throw new NotFoundHttpException(sprintf('"%s" is not a page number.', $typed));
        }

        $search = trim($request->query->getString('q'));
        $page = $this->repository->paginateAll($number, $search);

        if (!$page->exists()) {
            throw new NotFoundHttpException(sprintf('The admin list has %d pages, not %d.', $page->pageCount, $page->number));
        }

        return $this->render('index', [
            'page' => $page,
            'search' => $search,
            'groups' => $this->isMultilingual() ? $this->repository->findGroups($page->items) : [],
        ]);
    }

    public function new(Request $request): Response
    {
        $this->denyUnlessAdmin();
        $post = new ($this->postClass)();

        if (1 === \count($this->locales)) {
            $post->setLocale($this->locales[0]);
        }

        $original = $this->startTranslation($request, $post);
        $form = $this->form($post, $request, $original);
        $ledger = new SubmissionLedger($request->getSession());
        $createdId = $form->isSubmitted() ? $ledger->createdId($form) : null;

        if (null !== $createdId && null !== $created = $this->repository->find($createdId)) {
            $this->flash($request, 'error', 'admin.flash.already_recorded');

            return $this->redirectToEdit($created);
        }

        if ($form->isSubmitted() && $form->isValid() && $this->assignSlug($form, $post) && $this->termsMatchLanguage($form, $post) && $this->joinTranslationGroup($form, $post) && $this->save($form, $post)) {
            $ledger->record($form, (int) $post->getId());
            $this->flash($request, 'success', 'admin.flash.created');
            $this->saveCover($request, $form, $post);

            return $this->redirectToEdit($post);
        }

        return $this->render('edit', ['post' => $post, 'form' => $form->createView()], $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function edit(Request $request, int $id): Response
    {
        $this->denyUnlessAdmin();
        $post = $this->post($id);
        $savedSlug = $post->getSlug();
        $form = $this->form($post, $request, $this->isMultilingual() ? ($this->repository->findVersions($post)[0] ?? null) : null);

        if ($form->isSubmitted() && $form->isValid() && $this->assignSlug($form, $post) && $this->termsMatchLanguage($form, $post) && $this->joinTranslationGroup($form, $post) && $this->save($form, $post)) {
            if ($form->has('removeFeaturedImage') && true === $form->get('removeFeaturedImage')->getData()) {
                $this->mediaManager->removeCover($post);
            }

            $this->flash($request, 'success', 'admin.flash.updated');
            $this->saveCover($request, $form, $post);

            return $this->redirectToEdit($post);
        }

        $view = $form->createView();
        // The page links to the article at its saved address: the one refused may be none.
        $post->setSlug($savedSlug);

        return $this->render('edit', ['post' => $post, 'form' => $view], $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function delete(Request $request, int $id): Response
    {
        $this->denyUnlessAdmin();
        $post = $this->post($id);

        if (!$this->acceptsActionToken($request, 'mulertech_blog_delete_'.$id)) {
            return $this->redirectToEdit($post);
        }

        $this->mediaManager->delete($post);
        $this->flash($request, 'success', 'admin.flash.deleted');

        return new RedirectResponse($this->urlGenerator->generate('mulertech_blog_admin_index'));
    }

    public function publish(Request $request, int $id): Response
    {
        $this->denyUnlessAdmin();
        $post = $this->post($id);

        if (!$this->acceptsActionToken($request, 'mulertech_blog_publish_'.$id)) {
            return $this->redirectToEdit($post);
        }

        $this->publisher->publish($post);
        $this->flash($request, 'success', 'admin.flash.published');

        return $this->redirectToEdit($post);
    }

    /**
     * The date comes from a `datetime-local` field, in the server's time zone.
     */
    public function schedule(Request $request, int $id): Response
    {
        $this->denyUnlessAdmin();
        $post = $this->post($id);

        if (!$this->acceptsActionToken($request, 'mulertech_blog_publish_'.$id)) {
            return $this->redirectToEdit($post);
        }

        $value = $request->request->getString('published_at');
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);

        if (false === $at) {
            $this->flash($request, 'error', 'admin.flash.schedule_invalid', ['%value%' => $value]);

            return $this->redirectToEdit($post);
        }

        try {
            $this->publisher->schedule($post, $at);
            $this->flash($request, 'success', 'admin.flash.scheduled', ['%date%' => $at->format('d/m/Y H:i')]);
        } catch (\InvalidArgumentException) {
            $this->flash($request, 'error', 'admin.flash.schedule_past');
        } catch (\LogicException) {
            $this->flash($request, 'error', 'admin.flash.schedule_published');
        }

        return $this->redirectToEdit($post);
    }

    public function unpublish(Request $request, int $id): Response
    {
        $this->denyUnlessAdmin();
        $post = $this->post($id);

        if (!$this->acceptsActionToken($request, 'mulertech_blog_publish_'.$id)) {
            return $this->redirectToEdit($post);
        }

        $this->publisher->unpublish($post);
        $this->flash($request, 'success', 'admin.flash.unpublished');

        return $this->redirectToEdit($post);
    }

    public function addFile(Request $request, int $id): Response
    {
        $this->denyUnlessAdmin();
        $post = $this->post($id);

        if (!$this->acceptsActionToken($request, 'mulertech_blog_files_'.$id)) {
            return $this->redirectToEdit($post);
        }

        $file = $request->files->get('file');

        if (!$file instanceof UploadedFile) {
            $this->flash($request, 'error', 'admin.flash.file_missing');

            return $this->redirectToEdit($post);
        }

        try {
            $this->mediaManager->attach($post, $file);
            $this->flash($request, 'success', 'admin.flash.file_added', ['%name%' => $file->getClientOriginalName()]);
        } catch (FileRejected|ImageUnreadable $exception) {
            $this->flash($request, 'error', 'admin.flash.file_refused', ['%name%' => $file->getClientOriginalName(), '%reason%' => $exception->getMessage()]);
        }

        return $this->redirectToEdit($post);
    }

    public function removeFile(Request $request, int $id, int $fileId): Response
    {
        $this->denyUnlessAdmin();
        $post = $this->post($id);

        if (!$this->acceptsActionToken($request, 'mulertech_blog_files_'.$id)) {
            return $this->redirectToEdit($post);
        }

        $file = $this->attachedFile($post, $fileId);

        $this->mediaManager->detach($post, $file);
        $this->flash($request, 'success', 'admin.flash.file_removed', ['%name%' => $file->getFilename()]);

        return $this->redirectToEdit($post);
    }

    /**
     * The files of any article, drafts included, for the admin pages only: the response is
     * never stored, since a draft's files must not linger in a shared cache.
     */
    public function file(int $id, int $fileId): Response
    {
        $this->denyUnlessAdmin();
        $post = $this->post($id);
        $file = $post->getFeaturedImage()?->getId() === $fileId ? $post->getFeaturedImage() : $this->attachedFile($post, $fileId);

        $response = new BinaryFileResponse($this->fileManager->getAbsolutePath($file));
        $response->headers->set('Content-Type', $file->getMimeType());
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * `?translation_of=<id>&locale=<locale>`, from the "Translate into" links of the list:
     * the new article starts as the version of that one in that language.
     */
    private function startTranslation(Request $request, AbstractBlogPost $post): ?AbstractBlogPost
    {
        $id = $request->query->getString('translation_of');

        if (!$this->isMultilingual() || '' === $id) {
            return null;
        }

        $original = null !== ($originalId = RouteId::parse($id)) ? $this->repository->find($originalId) : null;

        if (null === $original) {
            throw new NotFoundHttpException(sprintf('No article %s to translate.', $id));
        }

        $locale = $request->query->getString('locale');

        if (\in_array($locale, $this->locales, true)) {
            $post->setLocale($locale);
        }

        $post->setTranslationOf($original);

        return $original;
    }

    /**
     * @return FormInterface<AbstractBlogPost>
     */
    private function form(AbstractBlogPost $post, Request $request, ?AbstractBlogPost $translationOf = null): FormInterface
    {
        /** @var FormInterface<AbstractBlogPost> $form */
        $form = $this->formFactory->create($this->postFormType, $post, [
            'locales' => $this->locales,
            'categories' => $this->categories->isEnabled() ? $this->categories->findAll() : null,
            'tags' => $this->tags->isEnabled() ? $this->tags->findAll() : null,
            'excerpt' => $this->excerpt,
            'ai_label' => $this->aiLabel,
            'translation_candidates' => $this->isMultilingual() ? $this->repository->findTranslationCandidates($post) : null,
            'translation_of' => $translationOf,
        ]);

        if (null === $post->getId()) {
            $form->add(SubmissionTokenType::FIELD, SubmissionTokenType::class);
        }

        $form->handleRequest($request);

        return $form;
    }

    /**
     * A blank slug is built from the title; one typed by hand must still be free in the
     * article's language, which no constraint on the field alone can know.
     *
     * @param FormInterface<AbstractBlogPost> $form
     */
    private function assignSlug(FormInterface $form, AbstractBlogPost $post): bool
    {
        $slug = $form->get('slug')->getData();

        if (!\is_string($slug) || '' === $slug) {
            try {
                $post->setSlug($this->slugGenerator->generate($post));
            } catch (\InvalidArgumentException) {
                $form->get('title')->addError(new FormError($this->translator->trans('mulertech_blog.title.no_slug', [], 'validators')));

                return false;
            }

            return true;
        }

        return !$this->refuseTakenSlug($form, $post);
    }

    /**
     * @param FormInterface<AbstractBlogPost> $form
     */
    private function refuseTakenSlug(FormInterface $form, AbstractBlogPost $post): bool
    {
        if (!$this->repository->isSlugTaken($post->getSlug(), $post->getLocale(), $post->getId())) {
            return false;
        }

        $form->get('slug')->addError(new FormError($this->translator->trans('mulertech_blog.slug.taken', ['%slug%' => $post->getSlug()], 'validators')));

        return true;
    }

    /**
     * Another request may take the slug once this one has found it free: the database then
     * refuses this one, and the form comes back with its text. A constraint of the site's own
     * is not a taken slug, and stays an error.
     *
     * @param FormInterface<AbstractBlogPost> $form
     */
    private function save(FormInterface $form, AbstractBlogPost $post): bool
    {
        try {
            $this->entityManager->persist($post);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            return $this->refuseTakenSlug($form, $post) ? false : throw $exception;
        }

        return true;
    }

    /**
     * An article is filed under terms of its own language: a French article under an
     * English category would show it on the English list.
     *
     * @param FormInterface<AbstractBlogPost> $form
     */
    private function termsMatchLanguage(FormInterface $form, AbstractBlogPost $post): bool
    {
        $matches = true;

        foreach (['category' => $post->getCategory() ? [$post->getCategory()] : [], 'tags' => $post->getTags()->toArray()] as $field => $terms) {
            foreach ($terms as $term) {
                if ($form->has($field) && $term->getLocale() !== $post->getLocale()) {
                    $form->get($field)->addError(new FormError($this->translator->trans('mulertech_blog.term.locale', ['%name%' => $term->getName(), '%term_locale%' => $term->getLocale(), '%locale%' => $post->getLocale()], 'validators')));
                    $matches = false;
                }
            }
        }

        return $matches;
    }

    /**
     * Joins the group of the article chosen as the original, or leaves the group when none
     * is. A group holds one version per language: the language chosen must be free in it,
     * which also holds when only the language changed.
     *
     * @param FormInterface<AbstractBlogPost> $form
     */
    private function joinTranslationGroup(FormInterface $form, AbstractBlogPost $post): bool
    {
        if (!$form->has('translationOf')) {
            return true;
        }

        $field = $form->get('translationOf');
        $original = $field->getData();
        \assert(null === $original || $original instanceof AbstractBlogPost);

        if (null !== $original && $original->getLocale() === $post->getLocale()) {
            $field->addError(new FormError($this->translator->trans('mulertech_blog.translation.same_locale', ['%title%' => $original->getTitle(), '%locale%' => $post->getLocale()], 'validators')));

            return false;
        }

        $post->setTranslationOf($original);
        $existing = $this->repository->findVersion($post->getTranslationGroup(), $post->getLocale(), $post->getId());

        if (null !== $existing) {
            $field->addError(new FormError($this->translator->trans('mulertech_blog.translation.taken', ['%title%' => $existing->getTitle(), '%locale%' => $post->getLocale()], 'validators')));

            return false;
        }

        return true;
    }

    private function isMultilingual(): bool
    {
        return \count($this->locales) > 1;
    }

    /**
     * The article is saved by then: a cover refused leaves it without, or with the one it
     * had, and says so.
     *
     * @param FormInterface<AbstractBlogPost> $form
     */
    private function saveCover(Request $request, FormInterface $form, AbstractBlogPost $post): void
    {
        $cover = $form->get('featuredImage')->getData();

        if (!$cover instanceof UploadedFile) {
            return;
        }

        try {
            $this->mediaManager->setCover($post, $cover);
        } catch (FileRejected|ImageUnreadable $exception) {
            $this->flash($request, 'error', 'admin.flash.file_refused', ['%name%' => $cover->getClientOriginalName(), '%reason%' => $exception->getMessage()]);
        }
    }

    private function post(int $id): AbstractBlogPost
    {
        return $this->repository->find($id) ?? throw new NotFoundHttpException(sprintf('No article %d.', $id));
    }

    private function attachedFile(AbstractBlogPost $post, int $fileId): FileInterface
    {
        return $post->getFiles()->findFirst(static fn (int $key, FileInterface $file): bool => $file->getId() === $fileId)
            ?? throw new NotFoundHttpException(sprintf('The article %d has no file %d.', $post->getId(), $fileId));
    }

    private function denyUnlessAdmin(): void
    {
        if (!$this->authorizationChecker->isGranted($this->adminRole)) {
            throw new AccessDeniedException(sprintf('The blog administration requires %s.', $this->adminRole));
        }
    }

    private function redirectToEdit(AbstractBlogPost $post): RedirectResponse
    {
        return new RedirectResponse($this->urlGenerator->generate('mulertech_blog_admin_edit', ['id' => $post->getId()]));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function render(string $template, array $parameters, int $status = Response::HTTP_OK): Response
    {
        return new Response($this->twig->render('@MulerTechBlog/admin/'.$template.'.html.twig', [
            'layout' => $this->adminLayout,
            'locales' => $this->locales,
            'categories_enabled' => $this->categories->isEnabled(),
            'tags_enabled' => $this->tags->isEnabled(),
            ...$parameters,
        ]), $status);
    }
}
