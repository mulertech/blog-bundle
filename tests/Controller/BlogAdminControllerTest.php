<?php

declare(strict_types=1);

namespace MulerTech\BlogBundle\Tests\Controller;

use MulerTech\BlogBundle\Controller\BlogAdminController;
use MulerTech\BlogBundle\Form\BlogPostType;
use MulerTech\BlogBundle\Service\BlogMediaManager;
use MulerTech\FileBundle\Image\WebpConverter;
use MulerTech\BlogBundle\Service\BlogPostPublisher;
use MulerTech\BlogBundle\Service\SlugGenerator;
use MulerTech\BlogBundle\Tests\Fixtures\AdminUser;
use MulerTech\BlogBundle\Tests\Fixtures\Entity\BlogPost;
use MulerTech\BlogBundle\Tests\Fixtures\Entity\File;
use MulerTech\BlogBundle\Tests\Fixtures\ExtendedBlogPostType;
use MulerTech\BlogBundle\Tests\Fixtures\InMemoryFileManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bridge\Twig\Extension\CsrfExtension;
use Symfony\Bridge\Twig\Extension\CsrfRuntime;
use Symfony\Bridge\Twig\Extension\FormExtension;
use Symfony\Bridge\Twig\Form\TwigRendererEngine;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Validator\Validation;
use Twig\RuntimeLoader\FactoryRuntimeLoader;

final class BlogAdminControllerTest extends AdminPageTestCase
{
    private bool $termsEnabled = true;
    private bool $excerptAndAiLabel = true;
    private InMemoryFileManager $fileManager;

    protected function setUp(): void
    {
        parent::setUp();

        $directory = sys_get_temp_dir().'/blog_admin_'.uniqid('', true);
        mkdir($directory, 0o775, true);
        $this->fileManager = new InMemoryFileManager($this->entityManager, $directory);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->fileManager->directory.'/*') ?: []);
        rmdir($this->fileManager->directory);
    }

    public function testTheListHoldsEveryArticleWithItsStatus(): void
    {
        $this->post('Publié', publishedAt: '2026-03-14');
        $this->post('Brouillon', publishedAt: null);
        $this->post('English', 'en');

        $page = $this->crawl($this->controller()->index($this->request()));

        self::assertSame(['English', 'Brouillon', 'Publié'], $page->filter('tbody a')->each(static fn (Crawler $link): string => $link->text()));
        self::assertStringContainsString('Publié le 14/03/2026', $page->filter('tbody tr')->eq(2)->text());
        self::assertStringContainsString('Brouillon', $page->filter('tbody tr')->eq(1)->text());
        self::assertCount(0, $page->filter('th:contains("Langue")'), 'one language, nothing to tell apart');
    }

    public function testTheListShowsTheLanguageOfASiteWithSeveral(): void
    {
        $this->post('English', 'en');

        $page = $this->crawl($this->controller(locales: ['fr', 'en'])->index($this->request()));

        self::assertSame('Langue', $page->filter('th')->eq(1)->text());
        self::assertSame('en', $page->filter('tbody td')->eq(1)->text());
    }

    public function testTheListSearchesTheTitles(): void
    {
        $this->post('Facturation électronique');
        $this->post('Autre');

        $page = $this->crawl($this->controller()->index($this->request(['q' => 'FACTURATION'])));

        self::assertSame(['Facturation électronique'], $page->filter('tbody a')->each(static fn (Crawler $link): string => $link->text()));
    }

    public function testAnEmptyListSaysSo(): void
    {
        self::assertStringContainsString('Aucun article.', $this->crawl($this->controller()->index($this->request()))->text());
    }

    public function testTheListIsPaginated(): void
    {
        foreach (range(1, 21) as $number) {
            $this->post('Article '.$number);
        }

        $page = $this->crawl($this->controller()->index($this->request(['page' => '2'])));

        self::assertCount(1, $page->filter('tbody tr'));
        self::assertSame('/admin/blog', $page->filter('nav a[rel=prev]')->attr('href'));
    }

    #[DataProvider('listPagesThatDoNotExist')]
    public function testAListPageThatDoesNotExistAnswersNotFound(string $page): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->controller()->index($this->request(['page' => $page]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function listPagesThatDoNotExist(): iterable
    {
        yield 'not a number' => ['deux'];
        yield 'beyond the last' => ['2'];
        yield 'beyond any integer' => ['99999999999999999999'];
    }

    public function testTheCreationFormHoldsTheSharedFields(): void
    {
        $page = $this->crawl($this->controller()->new($this->request()));

        self::assertSame('Nouvel article', $page->filter('h1')->text());
        foreach (['title', 'slug', 'content', 'excerpt', 'metaDescription', 'aiGenerated', 'featuredImage'] as $field) {
            self::assertCount(1, $page->filter(sprintf('[name="blog_post[%s]"]', $field)), $field);
        }
        self::assertCount(0, $page->filter('[name="blog_post[locale]"]'), 'one language, nothing to choose');
        self::assertCount(0, $page->filter('[name="blog_post[removeFeaturedImage]"]'), 'no cover yet');
        self::assertCount(1, $page->filter('textarea[data-mulertech-blog-editor]'));
        self::assertSame('1200', $page->filter('[data-cover-cropper]')->attr('data-cover-width'));
        self::assertSame('675', $page->filter('[data-cover-cropper]')->attr('data-cover-height'));
        self::assertSame('@mulertech/blog-bundle/admin.js', $page->filter('script[type=module]')->attr('src'));
    }

    public function testASiteWithSeveralLanguagesChoosesTheLanguageOfEachArticle(): void
    {
        $controller = $this->controller(locales: ['fr', 'en']);

        $page = $this->crawl($controller->new($this->request()));
        self::assertSame(['fr', 'en'], $page->filter('[name="blog_post[locale]"] option')->each(static fn (Crawler $option): ?string => $option->attr('value')));

        $controller->new($this->submit(['title' => 'Welcome', 'content' => 'Text.', 'locale' => 'en']));

        self::assertSame('en', $this->onlyPost()->getLocale());
    }

    public function testCreatingAnArticleSavesItAsADraftWithASlugFromItsTitle(): void
    {
        $response = $this->controller()->new($this->submit(['title' => 'Héberger un site', 'content' => str_repeat('mot ', 300), 'metaDescription' => 'Pourquoi.']));

        $post = $this->onlyPost();
        self::assertSame('heberger-un-site', $post->getSlug());
        self::assertSame('fr', $post->getLocale());
        self::assertSame('Pourquoi.', $post->getMetaDescription());
        self::assertSame(2, $post->getReadingTime());
        self::assertFalse($post->isPublished());
        self::assertSame('/admin/blog/'.$post->getId(), $this->redirect($response));
        self::assertSame(['Article créé.'], $this->flashes('success'));
    }

    public function testACoverSentWithTheArticleIsStoredForIt(): void
    {
        $this->controller()->new($this->submit(['title' => 'Illustré', 'content' => 'Texte.'], ['featuredImage' => $this->png('cover.png', 1200, 675)]));

        self::assertSame('cover.webp', $this->onlyPost()->getFeaturedImage()?->getFilename());
    }

    /**
     * The browser crops a cover of another size; one that reaches the server anyway is
     * refused, naming both sizes.
     */
    public function testACoverOfAnotherSizeIsRefused(): void
    {
        $response = $this->controller()->new($this->submit(['title' => 'Illustré', 'content' => 'Texte.'], ['featuredImage' => $this->png('cover.png', 1600, 900)]));

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString('doit mesurer exactement 1200×675 px, celle-ci mesure 1600×900 px', (string) $response->getContent());
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM blog_posts'));
    }

    public function testAnArticleWithoutTitleNorContentIsRefused(): void
    {
        $response = $this->controller()->new($this->submit(['title' => '', 'content' => '']));

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString('Le titre est obligatoire.', (string) $response->getContent());
        self::assertStringContainsString('Le contenu est obligatoire.', (string) $response->getContent());
    }

    /**
     * A creation leaves the property unset, an edition writes the emptied field to it.
     */
    #[DataProvider('emptiedFields')]
    public function testEmptyingARequiredFieldOfASavedArticleIsRefused(string $field, string $message): void
    {
        $post = $this->post('Bienvenue');

        $response = $this->controller(locales: ['fr', 'en'])->edit($this->submit([...['title' => 'Bienvenue', 'slug' => 'bienvenue', 'content' => 'Texte.', 'locale' => 'fr'], $field => '']), (int) $post->getId());

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString($message, (string) $response->getContent());
        $this->entityManager->clear();
        self::assertSame(['Bienvenue', 'Contenu.', 'fr'], [$this->onlyPost()->getTitle(), $this->onlyPost()->getContent(), $this->onlyPost()->getLocale()]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function emptiedFields(): iterable
    {
        yield 'title' => ['title', 'Le titre est obligatoire.'];
        yield 'content' => ['content', 'Le contenu est obligatoire.'];
        yield 'locale' => ['locale', 'La langue est obligatoire.'];
    }

    public function testAnArticleWithoutLanguageIsRefused(): void
    {
        $response = $this->controller(locales: ['fr', 'en'])->new($this->submit(['title' => 'Bienvenue', 'content' => 'Texte.', 'locale' => '']));

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString('La langue est obligatoire.', (string) $response->getContent());
    }

    public function testATitleWithoutLetterNorDigitIsRefused(): void
    {
        $response = $this->controller()->new($this->submit(['title' => '!!!', 'content' => 'Texte.']));

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString('Le titre doit contenir au moins une lettre ou un chiffre', $this->crawl($response)->filter('input[name="blog_post[title]"]')->ancestors()->first()->text());
    }

    /**
     * The page of a refused edition still links to the public page: at its saved address,
     * the one typed being no address at all.
     */
    #[TestWith(['a/b', 'Bienvenue'])]
    #[TestWith(['', ''])]
    public function testARefusedEditionOfAPublishedArticleKeepsTheLinkToItsPage(string $slug, string $title): void
    {
        $post = $this->post('Bienvenue');

        $response = $this->controller()->edit($this->submit(['title' => $title, 'slug' => $slug, 'content' => 'Texte.']), (int) $post->getId());

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        $page = $this->crawl($response);
        self::assertSame('/fr/blog/bienvenue', $page->selectLink('Voir l\'article')->attr('href'));
        self::assertSame($slug, (string) $page->filter('input[name="blog_post[slug]"]')->attr('value'));
    }

    /**
     * Its header is whole, so its size is read: only decoding it fails. The article is saved
     * by then, and sending the form again would write a second one.
     */
    public function testACoverThatCannotBeDecodedSaysSoOnTheSavedArticle(): void
    {
        $cover = $this->png('coupée.png', 1200, 675);
        file_put_contents($cover->getPathname(), substr((string) file_get_contents($cover->getPathname()), 0, 60));

        $response = $this->controller()->new($this->submit(['title' => 'Illustré', 'content' => 'Texte.'], ['featuredImage' => $cover]));

        self::assertSame('/admin/blog/'.$this->onlyPost()->getId(), $this->redirect($response));
        self::assertNull($this->onlyPost()->getFeaturedImage());
        self::assertStringContainsString('« coupée.png » n\'a pas pu être joint', implode($this->flashes('error')));
    }

    public function testAFormSentTwiceCreatesOneArticle(): void
    {
        $page = $this->crawl($this->controller()->new($this->request()));
        $fields = ['title' => 'Bienvenue', 'content' => 'Texte.', ...$this->hiddenFields($page)];

        $this->controller()->new($this->submit($fields));
        $response = $this->controller()->new($this->submit($fields));

        self::assertSame('/admin/blog/'.$this->onlyPost()->getId(), $this->redirect($response));
        self::assertSame(['Ce formulaire a déjà été enregistré : le second envoi n\'a rien ajouté ni modifié.'], $this->flashes('error'));
    }

    public function testTwoFormsWithTheSameTitleCreateTwoArticles(): void
    {
        foreach ([1, 2] as $ignored) {
            $page = $this->crawl($this->controller()->new($this->request()));
            $this->controller()->new($this->submit(['title' => 'Bienvenue', 'content' => 'Texte.', ...$this->hiddenFields($page)]));
        }

        self::assertCount(2, $this->entityManager->getRepository(BlogPost::class)->findAll());
    }

    /**
     * Two requests at once both find the slug free: the database refuses the second.
     */
    public function testASlugTakenWhileSavingIsRefusedKeepingTheText(): void
    {
        $this->takeSlugWhileSaving('blog_posts');

        $response = $this->controller()->new($this->submit(['title' => 'Bienvenue', 'content' => 'Texte à garder.']));

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString('Le slug « bienvenue » est déjà pris dans cette langue.', (string) $response->getContent());
        self::assertStringContainsString('Texte à garder.', (string) $response->getContent());
    }

    public function testASlugTypedByHandMustBeFreeInTheLanguage(): void
    {
        $this->post('Existant', slug: 'bienvenue');

        $response = $this->controller()->new($this->submit(['title' => 'Bienvenue', 'slug' => 'bienvenue', 'content' => 'Texte.']));

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString('Le slug « bienvenue » est déjà pris dans cette langue.', (string) $response->getContent());
    }

    public function testASlugTypedByHandMustBeAnAddress(): void
    {
        $response = $this->controller()->new($this->submit(['title' => 'Bienvenue', 'slug' => 'Pas une adresse', 'content' => 'Texte.']));

        self::assertStringContainsString('Le slug ne contient que des lettres minuscules, des chiffres et des tirets.', (string) $response->getContent());
    }

    public function testEditingAnArticleKeepsItsSlugUnlessChanged(): void
    {
        $post = $this->post('Bienvenue', slug: 'bienvenue');

        $this->controller()->edit($this->submit(['title' => 'Bienvenue à tous', 'slug' => 'bienvenue', 'content' => 'Nouveau.']), (int) $post->getId());

        self::assertSame('bienvenue', $post->getSlug());
        self::assertSame('Bienvenue à tous', $post->getTitle());
        self::assertSame(['Article enregistré.'], $this->flashes('success'));
    }

    public function testTheEditPageOffersPublicationAndTheFiles(): void
    {
        $post = $this->post('Brouillon', publishedAt: null);

        $page = $this->crawl($this->controller()->edit($this->request(), (int) $post->getId()));

        self::assertSame('Modifier l\'article', $page->filter('h1')->text());
        self::assertSame('Publier', $page->filter('form[action$="/publish"] button')->text());
        self::assertSame(self::TOKEN, $page->filter('form[action$="/publish"] input[name=_token]')->attr('value'));
        self::assertStringContainsString('« Brouillon »', (string) $page->filter('form[action$="/delete"]')->attr('data-mulertech-blog-confirm'));
        self::assertSame('Fichiers joints', $page->filter('section h2')->text());
    }

    public function testAPublishedArticleOffersToBeSeenAndUnpublished(): void
    {
        $post = $this->post('Publié', slug: 'publie');

        $page = $this->crawl($this->controller()->edit($this->request(), (int) $post->getId()));

        self::assertSame('Dépublier', $page->filter('form[action$="/unpublish"] button')->text());
        self::assertSame('/fr/blog/publie', $page->filter('a[target=_blank]')->last()->attr('href'));
        self::assertSame(sprintf('/admin/blog/%d/preview', $post->getId()), $page->filter('a[target=_blank]')->first()->attr('href'));
    }

    public function testTheCoverOfAnArticleCanBeRemoved(): void
    {
        $post = $this->post('Illustré', slug: 'illustre');
        $this->media()->setCover($post, $this->png('cover.png', 1200, 675));

        $page = $this->crawl($this->controller()->edit($this->request(), (int) $post->getId()));
        self::assertSame(sprintf('/admin/blog/%d/files/%d', $post->getId(), $post->getFeaturedImage()?->getId()), $page->filter('form img')->attr('src'));

        $this->controller()->edit($this->submit(['title' => 'Illustré', 'slug' => $post->getSlug(), 'content' => 'Texte.', 'removeFeaturedImage' => '1']), (int) $post->getId());

        self::assertNull($post->getFeaturedImage());
    }

    public function testTheFieldsOfTheSiteFormAreSavedToo(): void
    {
        $page = $this->crawl($this->controller(formType: ExtendedBlogPostType::class)->new($this->request()));
        self::assertCount(1, $page->filter('[name="extended_blog_post[metaDescription]"]'));
        self::assertCount(1, $page->filter('[name="extended_blog_post[subtitle]"]'));

        $this->controller(formType: ExtendedBlogPostType::class)->new($this->submit(['title' => 'Avec sous-titre', 'content' => 'Texte.', 'subtitle' => 'Sous-titre.'], name: 'extended_blog_post'));

        self::assertSame('Sous-titre.', $this->onlyPost()->getSubtitle());
    }

    public function testPublishingAndUnpublishingKeepTheFirstDate(): void
    {
        $post = $this->post('Brouillon', publishedAt: null);

        $response = $this->controller()->publish($this->post_(['_token' => self::TOKEN]), (int) $post->getId());
        self::assertTrue($post->isPublished());
        self::assertEquals($this->clock->now(), $post->getPublishedAt());
        self::assertSame('/admin/blog/'.$post->getId(), $this->redirect($response));

        $this->controller()->unpublish($this->post_(['_token' => self::TOKEN]), (int) $post->getId());
        self::assertFalse($post->isPublished());
        self::assertSame(['Article publié.', 'Article dépublié.'], $this->flashes('success'));
    }

    public function testAnArticleIsFiledUnderACategoryAndTags(): void
    {
        $hosting = $this->category('Hébergement');
        $security = $this->tag('Sécurité');
        $speed = $this->tag('Performance');

        $page = $this->crawl($this->controller()->new($this->request()));
        self::assertSame(['', (string) $hosting->getId()], $page->filter('select[name="blog_post[category]"] option')->each(static fn (Crawler $option): string => (string) $option->attr('value')));
        self::assertCount(2, $page->filter('input[name="blog_post[tags][]"]'));
        // In columns, each box beside its own name: a site with dozens of tags would
        // otherwise stretch the form into one long column.
        self::assertStringContainsString('lg:grid-cols-6', (string) $page->filter('#blog_post_tags')->attr('class'));
        self::assertEqualsCanonicalizing(['Sécurité', 'Performance'], $page->filter('#blog_post_tags > div')->each(static fn (Crawler $option): string => $option->filter('input + label')->text()));

        $this->controller()->new($this->submit([
            'title' => 'Classé',
            'content' => 'Texte.',
            'category' => (string) $hosting->getId(),
            'tags' => [(string) $security->getId(), (string) $speed->getId()],
        ]));
        $this->entityManager->clear();

        $post = $this->onlyPost();
        self::assertSame('Hébergement', $post->getCategory()?->getName());
        self::assertEqualsCanonicalizing(['Sécurité', 'Performance'], array_map(static fn ($tag): string => $tag->getName(), $post->getTags()->toArray()));

        $this->controller()->edit($this->submit(['title' => 'Classé', 'content' => 'Texte.', 'category' => '', 'tags' => [(string) $security->getId()]]), (int) $post->getId());
        $this->entityManager->clear();

        $post = $this->onlyPost();
        self::assertNull($post->getCategory());
        self::assertSame(['Sécurité'], array_map(static fn ($tag): string => $tag->getName(), $post->getTags()->toArray()));
    }

    public function testATermOfAnotherLanguageIsRefused(): void
    {
        $hosting = $this->category('Hosting', 'en');
        $tag = $this->tag('Security', 'en');

        $response = $this->controller(locales: ['fr', 'en'])->new($this->submit([
            'title' => 'Classé',
            'content' => 'Texte.',
            'locale' => 'fr',
            'category' => (string) $hosting->getId(),
            'tags' => [(string) $tag->getId()],
        ]));

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        $text = $this->crawl($response)->text();
        self::assertStringContainsString('« Hosting » est en en, l\'article en fr', $text);
        self::assertStringContainsString('« Security » est en en, l\'article en fr', $text);
        self::assertSame([], $this->entityManager->getRepository(BlogPost::class)->findAll());
        self::assertStringContainsString('Hosting (en)', (string) $this->controller(locales: ['fr', 'en'])->new($this->request())->getContent());
    }

    public function testASiteWithoutTermsShowsNeitherField(): void
    {
        $this->termsEnabled = false;

        $page = $this->crawl($this->controller()->new($this->request()));

        self::assertCount(0, $page->filter('[name="blog_post[category]"]'));
        self::assertCount(0, $page->filter('[name="blog_post[tags][]"]'));
        self::assertCount(0, $this->crawl($this->controller()->index($this->request()))->filter('a[href="/admin/blog/categories"]'));
    }

    public function testASiteWithoutExcerptNorAiLabelShowsNeitherFieldAndStillSaves(): void
    {
        $this->excerptAndAiLabel = false;

        $page = $this->crawl($this->controller()->new($this->request()));
        self::assertCount(0, $page->filter('[name="blog_post[excerpt]"]'));
        self::assertCount(0, $page->filter('[name="blog_post[aiGenerated]"]'));

        $this->controller()->new($this->submit(['title' => 'Bienvenue', 'content' => 'Texte.']));

        self::assertNull($this->onlyPost()->getExcerpt());
        self::assertFalse($this->onlyPost()->isAiGenerated());
    }

    public function testASingleLanguageSiteHasNoTranslationToLink(): void
    {
        $this->post('Bienvenue');

        self::assertCount(0, $this->crawl($this->controller()->new($this->request()))->filter('[name="blog_post[translationOf]"]'));
        self::assertCount(0, $this->crawl($this->controller()->index($this->request()))->filter('th:contains("Traductions")'));
    }

    public function testAnArticleIsSavedAsTheTranslationOfAnother(): void
    {
        $original = $this->post('Bienvenue');
        $controller = $this->controller(locales: ['fr', 'en']);

        $page = $this->crawl($controller->new($this->request()));
        self::assertSame(['', (string) $original->getId()], $page->filter('[name="blog_post[translationOf]"] option')->each(static fn (Crawler $option): ?string => $option->attr('value')));
        self::assertSame('Bienvenue (fr)', $page->filter('[name="blog_post[translationOf]"] option')->eq(1)->text());

        $response = $controller->new($this->submit(['title' => 'Welcome', 'content' => 'Text.', 'locale' => 'en', 'translationOf' => (string) $original->getId()]));

        self::assertInstanceOf(RedirectResponse::class, $response);
        $translation = $this->entityManager->getRepository(BlogPost::class)->findOneBy(['locale' => 'en']);
        self::assertSame($original->getTranslationGroup(), $translation?->getTranslationGroup());
    }

    public function testAGroupHoldsOneVersionPerLanguage(): void
    {
        $original = $this->post('Bienvenue');
        $this->post('Welcome', 'en')->setTranslationOf($original);
        $this->entityManager->flush();

        $response = $this->controller(locales: ['fr', 'en'])->new($this->submit(['title' => 'Hello', 'content' => 'Text.', 'locale' => 'en', 'translationOf' => (string) $original->getId()]));

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString('« Welcome » est déjà la version en en de cet article : une seule version par langue.', $this->crawl($response)->text());
        self::assertCount(2, $this->entityManager->getRepository(BlogPost::class)->findAll());
    }

    public function testATranslationIsInAnotherLanguage(): void
    {
        $original = $this->post('Bienvenue');

        $response = $this->controller(locales: ['fr', 'en'])->new($this->submit(['title' => 'Salut', 'content' => 'Texte.', 'locale' => 'fr', 'translationOf' => (string) $original->getId()]));

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString('« Bienvenue » est déjà en fr : une traduction est dans une autre langue.', $this->crawl($response)->text());
    }

    public function testChangingOnlyTheLanguageStillKeepsOneVersionPerLanguage(): void
    {
        $original = $this->post('Bienvenue');
        $translation = $this->post('Welcome', 'en')->setTranslationOf($original);
        $this->entityManager->flush();

        $response = $this->controller(locales: ['fr', 'en'])->edit($this->submit(['title' => 'Welcome', 'slug' => 'welcome', 'content' => 'Text.', 'locale' => 'fr', 'translationOf' => (string) $original->getId()]), (int) $translation->getId());

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString('« Bienvenue » est déjà en fr', $this->crawl($response)->text());
    }

    public function testTheEditFormShowsTheLinkedVersionAndCanUnlinkIt(): void
    {
        $original = $this->post('Bienvenue');
        $translation = $this->post('Welcome', 'en')->setTranslationOf($original);
        $this->entityManager->flush();
        $controller = $this->controller(locales: ['fr', 'en']);

        $page = $this->crawl($controller->edit($this->request(), (int) $translation->getId()));
        self::assertSame((string) $original->getId(), $page->filter('[name="blog_post[translationOf]"] option[selected]')->attr('value'));

        $controller->edit($this->submit(['title' => 'Welcome', 'slug' => 'welcome', 'content' => 'Text.', 'locale' => 'en', 'translationOf' => '']), (int) $translation->getId());

        self::assertNotSame($original->getTranslationGroup(), $translation->getTranslationGroup());
    }

    public function testTheListLinksTheVersionsAndOffersTheMissingOnes(): void
    {
        $original = $this->post('Bienvenue');
        $translation = $this->post('Welcome', 'en')->setTranslationOf($original);
        $alone = $this->post('Seul');
        $this->entityManager->flush();

        $page = $this->crawl($this->controller(locales: ['fr', 'en'])->index($this->request()));
        $row = static fn (string $title): Crawler => $page->filter('tbody tr')->reduce(static fn (Crawler $tr): bool => str_contains($tr->filter('td')->eq(0)->text(), $title));

        self::assertSame('Traductions', $page->filter('th')->eq(2)->text());
        self::assertSame(sprintf('/admin/blog/%d', $translation->getId()), $row('Bienvenue')->filter('td')->eq(2)->filter('a')->attr('href'));
        self::assertSame('en', $row('Bienvenue')->filter('td')->eq(2)->text());
        self::assertSame(sprintf('/admin/blog/new?translation_of=%d&locale=en', $alone->getId()), $row('Seul')->filter('td')->eq(2)->filter('a')->attr('href'));
        self::assertSame('Traduire en en', $row('Seul')->filter('td')->eq(2)->text());
    }

    public function testTranslatingOpensANewArticleAlreadyLinked(): void
    {
        $original = $this->post('Bienvenue');

        $page = $this->crawl($this->controller(locales: ['fr', 'en'])->new($this->request(['translation_of' => (string) $original->getId(), 'locale' => 'en'])));

        self::assertSame('en', $page->filter('[name="blog_post[locale]"] option[selected]')->attr('value'));
        self::assertSame((string) $original->getId(), $page->filter('[name="blog_post[translationOf]"] option[selected]')->attr('value'));
    }

    public function testTranslatingAnUnknownArticleAnswersNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('No article 99 to translate.');

        $this->controller(locales: ['fr', 'en'])->new($this->request(['translation_of' => '99', 'locale' => 'en']));
    }

    public function testTranslatingAnIdentifierBeyondTheDatabaseAnswersNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('No article 99999999999 to translate.');

        $this->controller(locales: ['fr', 'en'])->new($this->request(['translation_of' => '99999999999', 'locale' => 'en']));
    }

    public function testTheListLeadsToTheCategoriesAndTags(): void
    {
        $page = $this->crawl($this->controller()->index($this->request()));

        self::assertCount(1, $page->filter('a[href="/admin/blog/categories"]'));
        self::assertCount(1, $page->filter('a[href="/admin/blog/tags"]'));
    }

    public function testADraftIsScheduledThenPublishedEarlier(): void
    {
        $post = $this->post('À venir', publishedAt: null);

        $response = $this->controller()->schedule($this->post_(['_token' => self::TOKEN, 'published_at' => '2026-07-14T08:30']), (int) $post->getId());

        self::assertSame('/admin/blog/'.$post->getId(), $this->redirect($response));
        self::assertTrue($post->isScheduledAt($this->clock->now()));
        self::assertEquals(new \DateTimeImmutable('2026-07-14 08:30'), $post->getPublishedAt());
        self::assertSame(['Article programmé pour le 14/07/2026 08:30.'], $this->flashes('success'));

        $page = $this->crawl($this->controller()->edit($this->request(), (int) $post->getId()));
        self::assertStringContainsString('Programmé pour le 14/07/2026 à 08:30', $page->text());
        self::assertSame('2026-07-14T08:30', $page->filter('input[name="published_at"]')->attr('value'));
        // On a line of its own, below the buttons: the label, the date and the button read
        // as one setting.
        $schedule = $page->filter('form[action$="/schedule"]');
        self::assertStringContainsString('border-t', (string) $schedule->attr('class'));
        self::assertSame(['Publier le', 'Programmer'], [$schedule->filter('label')->text(), $schedule->filter('button')->text()]);
        self::assertCount(0, $page->filter('.flex form[action$="/schedule"]'), 'not among the buttons of the first line');
        self::assertStringContainsString('Publier maintenant', $page->text());

        $this->controller()->publish($this->post_(['_token' => self::TOKEN]), (int) $post->getId());
        self::assertTrue($post->isVisibleAt($this->clock->now()));
        self::assertEquals($this->clock->now(), $post->getPublishedAt());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedSchedules(): iterable
    {
        yield 'not a date' => ['demain', '« demain » n\'est pas une date de publication.'];
        yield 'in the past' => ['2026-06-30T12:00', 'La date de publication programmée doit être à venir. Pour publier tout de suite, utilisez « Publier ».'];
    }

    #[DataProvider('refusedSchedules')]
    public function testAScheduleThatIsNotAFutureDateIsRefused(string $value, string $message): void
    {
        $post = $this->post('Brouillon', publishedAt: null);

        $this->controller()->schedule($this->post_(['_token' => self::TOKEN, 'published_at' => $value]), (int) $post->getId());

        self::assertFalse($post->isPublished());
        self::assertSame([$message], $this->flashes('error'));
    }

    public function testAnArticlePublishedBeforeKeepsItsDate(): void
    {
        $post = $this->post('Publié', publishedAt: '2026-03-14 10:00');
        $post->unpublish();
        $this->entityManager->flush();

        $page = $this->crawl($this->controller()->edit($this->request(), (int) $post->getId()));
        self::assertCount(0, $page->filter('input[name="published_at"]'));

        $this->controller()->schedule($this->post_(['_token' => self::TOKEN, 'published_at' => '2026-08-01T10:00']), (int) $post->getId());

        self::assertEquals(new \DateTimeImmutable('2026-03-14 10:00'), $post->getPublishedAt());
        self::assertSame(['Cet article a déjà été publié et garde sa date de première publication. Il ne peut pas être programmé.'], $this->flashes('error'));
    }

    public function testTheListShowsAScheduledArticle(): void
    {
        $this->post('À venir', publishedAt: '2026-07-14 08:30');

        $page = $this->crawl($this->controller()->index($this->request()));

        self::assertStringContainsString('Programmé pour le 14/07/2026 à 08:30', $page->filter('tbody tr')->text());
    }

    public function testDeletingAnArticleRemovesItAndItsFiles(): void
    {
        $post = $this->post('À supprimer');
        $this->media()->setCover($post, $this->png('cover.png', 1200, 675));

        $response = $this->controller()->delete($this->post_(['_token' => self::TOKEN]), (int) $post->getId());

        self::assertSame('/admin/blog', $this->redirect($response));
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM blog_posts'));
        self::assertSame([], glob($this->fileManager->directory.'/*'));
    }

    public function testAFileIsAttachedThenInsertedAsAReference(): void
    {
        $post = $this->post('Avec fichier');

        $this->controller()->addFile($this->post_(['_token' => self::TOKEN], ['file' => $this->png('schéma.png', 10, 10)]), (int) $post->getId());

        $file = $post->getFiles()->first();
        self::assertInstanceOf(File::class, $file);
        self::assertSame(['« schéma.png » est joint à l\'article.'], $this->flashes('success'));

        $page = $this->crawl($this->controller()->edit($this->request(), (int) $post->getId()));
        self::assertSame(sprintf('![schéma.webp](blog-file:%d)', $file->getId()), $page->filter('[data-mulertech-blog-insert]')->attr('data-mulertech-blog-insert'));
    }

    public function testADocumentIsInsertedAsALink(): void
    {
        $post = $this->post('Avec document');
        $file = $this->media()->attach($post, $this->pdf('devis.pdf'));

        $page = $this->crawl($this->controller()->edit($this->request(), (int) $post->getId()));

        self::assertSame(sprintf('[devis.pdf](blog-file:%d)', $file->getId()), $page->filter('[data-mulertech-blog-insert]')->attr('data-mulertech-blog-insert'));
    }

    public function testAFileRefusedByTheStorageSaysWhy(): void
    {
        $post = $this->post('Avec fichier');
        $path = (string) tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($path, 'binary');

        $this->controller()->addFile($this->post_(['_token' => self::TOKEN], ['file' => new UploadedFile($path, 'virus.exe', null, test: true)]), (int) $post->getId());

        self::assertSame(['« virus.exe » n\'a pas pu être joint : File type "exe" is not allowed.'], $this->flashes('error'));
        self::assertCount(0, $post->getFiles());
    }

    public function testAStorageFaultIsNotPassedOffAsARefusal(): void
    {
        $post = $this->post('Avec fichier');
        $path = (string) tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($path, 'content');

        try {
            $this->controller()->addFile($this->post_(['_token' => self::TOKEN], ['file' => new UploadedFile($path, 'rapport.fail', null, test: true)]), (int) $post->getId());
            self::fail('A storage fault must reach the error handling of the site.');
        } catch (FileException $fault) {
            self::assertStringContainsString('Cannot write file to destination directory', $fault->getMessage());
        }

        self::assertSame([], $this->flashes('error'));
        self::assertCount(0, $post->getFiles());
    }

    public function testSendingNoFileSaysSo(): void
    {
        $post = $this->post('Avec fichier');

        $this->controller()->addFile($this->post_(['_token' => self::TOKEN]), (int) $post->getId());

        self::assertSame(['Choisissez un fichier à joindre.'], $this->flashes('error'));
    }

    public function testAnAttachedFileIsRemovedAndDeleted(): void
    {
        $post = $this->post('Avec fichier');
        $file = $this->media()->attach($post, $this->png('schéma.png', 10, 10));

        $this->controller()->removeFile($this->post_(['_token' => self::TOKEN]), (int) $post->getId(), (int) $file->getId());

        self::assertCount(0, $post->getFiles());
        self::assertSame(['« schéma.webp » est retiré et supprimé.'], $this->flashes('success'));
    }

    public function testAFileOfAnotherArticleCannotBeRemovedThroughThisOne(): void
    {
        $post = $this->post('Sans fichier');
        $file = $this->media()->attach($this->post('Autre'), $this->png('a.png', 10, 10));

        $this->expectException(NotFoundHttpException::class);

        $this->controller()->removeFile($this->post_(['_token' => self::TOKEN]), (int) $post->getId(), (int) $file->getId());
    }

    /**
     * A draft's images show in the admin, and never reach a shared cache.
     */
    public function testTheFilesOfADraftAreServedToTheAdminOnly(): void
    {
        $draft = $this->post('Brouillon', publishedAt: null);
        $this->media()->setCover($draft, $this->png('cover.png', 1200, 675));
        $file = $this->media()->attach($draft, $this->pdf('devis.pdf'));

        $cover = $this->controller()->file((int) $draft->getId(), (int) $draft->getFeaturedImage()?->getId());
        self::assertInstanceOf(BinaryFileResponse::class, $cover);
        self::assertSame('image/webp', $cover->headers->get('Content-Type'));
        self::assertTrue($cover->headers->hasCacheControlDirective('no-store'));

        self::assertSame('application/pdf', $this->controller()->file((int) $draft->getId(), (int) $file->getId())->headers->get('Content-Type'));
    }

    public function testAnUnknownArticleAnswersNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->controller()->edit($this->request(), 999);
    }

    /**
     * @param \Closure(BlogAdminController): Response $action
     */
    #[DataProvider('actions')]
    public function testEveryActionRequiresTheAdminRole(\Closure $action): void
    {
        $this->granted = false;

        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage('The blog administration requires ROLE_ADMIN.');

        $action($this->controller());
    }

    /**
     * @return iterable<string, array{\Closure(BlogAdminController): Response}>
     */
    public static function actions(): iterable
    {
        yield 'list' => [static fn (BlogAdminController $controller): Response => $controller->index(new Request())];
        yield 'create' => [static fn (BlogAdminController $controller): Response => $controller->new(new Request())];
        yield 'edit' => [static fn (BlogAdminController $controller): Response => $controller->edit(new Request(), 1)];
        yield 'delete' => [static fn (BlogAdminController $controller): Response => $controller->delete(new Request(), 1)];
        yield 'publish' => [static fn (BlogAdminController $controller): Response => $controller->publish(new Request(), 1)];
        yield 'unpublish' => [static fn (BlogAdminController $controller): Response => $controller->unpublish(new Request(), 1)];
        yield 'attach' => [static fn (BlogAdminController $controller): Response => $controller->addFile(new Request(), 1)];
        yield 'detach' => [static fn (BlogAdminController $controller): Response => $controller->removeFile(new Request(), 1, 1)];
        yield 'file' => [static fn (BlogAdminController $controller): Response => $controller->file(1, 1)];
    }

    /**
     * @param \Closure(BlogAdminController, Request, int): Response $action
     */
    #[DataProvider('changes')]
    public function testAChangeFromAnExpiredPageIsRefusedAndExplained(\Closure $action): void
    {
        $post = $this->post('Article', publishedAt: null);

        $response = $action($this->controller(), $this->post_(['_token' => 'expired']), (int) $post->getId());

        self::assertSame('/admin/blog/'.$post->getId(), $this->redirect($response));
        self::assertSame(['La page a expiré, rien n\'a été modifié. Recommencez.'], $this->flashes('error'));
        self::assertSame([], $this->flashes('success'));
        self::assertNull($this->onlyPost()->getPublishedAt());
    }

    /**
     * PHP drops every field of a request above `post_max_size`, the token included: an
     * expired page would be the wrong cause to give.
     */
    public function testAFileAboveTheServerLimitIsNotPassedOffAsAnExpiredPage(): void
    {
        $post = $this->post('Article');
        $request = $this->post_([]);
        $request->headers->set('Content-Length', '99000000');

        $response = $this->controller()->addFile($request, (int) $post->getId());

        self::assertSame('/admin/blog/'.$post->getId(), $this->redirect($response));
        self::assertSame(['L\'envoi dépasse la taille acceptée par le serveur : rien n\'a été enregistré.'], $this->flashes('error'));
    }

    /**
     * @return iterable<string, array{\Closure(BlogAdminController, Request, int): Response}>
     */
    public static function changes(): iterable
    {
        yield 'delete' => [static fn (BlogAdminController $controller, Request $request, int $id): Response => $controller->delete($request, $id)];
        yield 'publish' => [static fn (BlogAdminController $controller, Request $request, int $id): Response => $controller->publish($request, $id)];
        yield 'unpublish' => [static fn (BlogAdminController $controller, Request $request, int $id): Response => $controller->unpublish($request, $id)];
        yield 'schedule' => [static fn (BlogAdminController $controller, Request $request, int $id): Response => $controller->schedule($request, $id)];
        yield 'attach' => [static fn (BlogAdminController $controller, Request $request, int $id): Response => $controller->addFile($request, $id)];
        yield 'detach' => [static fn (BlogAdminController $controller, Request $request, int $id): Response => $controller->removeFile($request, $id, 1)];
    }

    /**
     * @param list<string> $locales
     */
    private function controller(array $locales = ['fr'], string $formType = BlogPostType::class): BlogAdminController
    {
        return new BlogAdminController(
            $this->repository(),
            $this->categories($this->termsEnabled),
            $this->tags($this->termsEnabled),
            $this->entityManager,
            $this->media(),
            new BlogPostPublisher($this->entityManager, $this->clock),
            new SlugGenerator($this->repository()),
            $this->fileManager,
            $this->formFactory(),
            $this->twig,
            $this->urlGenerator,
            $this->authorizationChecker(),
            $this->csrfTokenManager(),
            $this->translator,
            BlogPost::class,
            $formType,
            $locales,
            'base.html.twig',
            'ROLE_ADMIN',
            $this->excerptAndAiLabel,
            $this->excerptAndAiLabel,
        );
    }

    private function media(): BlogMediaManager
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new AdminUser(), 'main', ['ROLE_ADMIN']));

        return new BlogMediaManager($this->fileManager, $tokenStorage, $this->entityManager, new WebpConverter());
    }

    /**
     * @param array<string, mixed>        $fields
     * @param array<string, UploadedFile> $files
     */
    private function submit(array $fields, array $files = [], string $name = 'blog_post'): Request
    {
        return $this->post_([$name => $fields], [$name => $files]);
    }






    private function onlyPost(): BlogPost
    {
        $posts = $this->entityManager->getRepository(BlogPost::class)->findAll();
        self::assertCount(1, $posts);

        return $posts[0];
    }

    private function png(string $name, int $width, int $height): UploadedFile
    {
        \assert($width > 0 && $height > 0);
        $path = (string) tempnam(sys_get_temp_dir(), 'upload');
        imagepng(imagecreatetruecolor($width, $height), $path);

        return new UploadedFile($path, $name, 'image/png', test: true);
    }

    private function pdf(string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($path, "%PDF-1.4\n%%EOF");

        return new UploadedFile($path, $name, 'application/pdf', test: true);
    }
}
