<?php

declare(strict_types=1);

namespace MulerTech\BlogBundle\Tests\Functional;

use MulerTech\BlogBundle\Tests\Functional\App\Entity\Article;
use MulerTech\BlogBundle\Tests\Functional\App\Security\Editor;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What an editor and a visitor go through, in an application holding the blog alone.
 */
final class BlogTest extends FunctionalTestCase
{
    public function testAnArticleIsWrittenIllustratedPublishedThenRead(): void
    {
        $this->client->loginUser(new Editor());

        $this->client->request('GET', '/admin/blog/new');
        self::assertResponseIsSuccessful();
        $form = $this->client->getCrawler()->selectButton('Enregistrer')->form([
            'blog_post[title]' => 'Héberger son site en France',
            'blog_post[content]' => "## Pourquoi\n\nUn **bon** hébergeur.",
            'blog_post[metaDescription]' => 'Pourquoi un hébergeur en France.',
        ]);
        $form['blog_post[featuredImage]']->upload($this->image(1200, 675));
        $this->client->submit($form);

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Article créé.');
        self::assertSelectorTextContains('body', 'Brouillon');
        self::assertNotNull($this->article()->getCreatedAt(), 'the lifecycle callbacks of the mapped superclass run');

        $this->client->request('GET', '/blog/heberger-son-site-en-france');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a draft has no public page');

        $this->client->request('GET', '/admin/blog/'.$this->article()->getId());
        $this->client->submit($this->client->getCrawler()->selectButton('Publier')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Article publié.');

        $page = $this->client->request('GET', '/blog/heberger-son-site-en-france');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Héberger son site en France');
        self::assertSelectorTextSame('.prose strong', 'bon');
        self::assertSame('Pourquoi un hébergeur en France.', $page->filter('meta[property="og:description"]')->attr('content'));

        $this->client->request('GET', (string) $page->filter('article img')->attr('src'));
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/webp');

        $this->client->request('GET', '/blog');
        self::assertSelectorTextContains('article h2', 'Héberger son site en France');
    }

    /**
     * The card platforms show is derived by seo-bundle from the featured image.
     */
    public function testAPublishedArticleIsSharedWithACardOfItsImage(): void
    {
        $this->publishedWithCover('Illustré');

        $card = (string) $this->client->request('GET', '/blog/illustre')->filter('meta[property="og:image"]')->attr('content');
        self::assertMatchesRegularExpression('#^http://localhost/social-card/blog/image-\d+-[0-9a-f]{8}\.jpg$#', $card);

        $this->client->request('GET', $card);
        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        $size = getimagesize($response->getFile()->getPathname());
        self::assertIsArray($size);
        self::assertSame([1200, 630, 'image/jpeg'], [$size[0], $size[1], $size['mime']]);
    }

    public function testTheArticleIsListedInTheSitemapAndLlmsTxt(): void
    {
        $this->publishedWithCover('Illustré');

        $this->client->request('GET', '/sitemap.xml');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<loc>http://localhost/blog</loc>', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('<loc>http://localhost/blog/illustre</loc>', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/llms.txt');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString("## Blog\n", (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('[Illustré](http://localhost/blog/illustre)', (string) $this->client->getResponse()->getContent());
    }

    public function testAnAttachedImageInsertedInTheContentIsShownOnThePage(): void
    {
        $article = $this->publishedWithCover('Illustré');
        $editPage = $this->client->request('GET', '/admin/blog/'.$article->getId());
        $upload = $editPage->selectButton('Joindre')->form();
        $upload['file']->upload($this->image(40, 30));
        $this->client->submit($upload);

        $reference = (string) $this->client->followRedirect()->filter('[data-mulertech-blog-insert]')->attr('data-mulertech-blog-insert');
        self::assertMatchesRegularExpression('/^!\[[^\]]+\]\(blog-file:\d+\)$/', $reference);

        $form = $this->client->getCrawler()->selectButton('Enregistrer')->form();
        $form['blog_post[content]'] = 'Voir le schéma : '.$reference;
        $this->client->submit($form);

        $image = $this->client->request('GET', '/blog/illustre')->filter('.prose img');
        self::assertMatchesRegularExpression('#^/blog/illustre/files/\d+$#', (string) $image->attr('src'));
        $this->client->request('GET', (string) $image->attr('src'));
        self::assertResponseIsSuccessful();
    }

    public function testTheAdministrationIsClosedToAnonymousVisitors(): void
    {
        $this->client->request('GET', '/admin/blog');

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /**
     * The structured data script passes the CSP of csp-bundle, which a missing nonce would
     * fail in the browser with nothing on the page to show it.
     */
    public function testTheStructuredDataCarriesTheNonceOfTheSitePolicy(): void
    {
        $this->publishedWithCover('Illustré');

        $script = $this->client->request('GET', '/blog/illustre')->filter('script[type="application/ld+json"]');
        $nonce = (string) $script->attr('nonce');

        self::assertNotSame('', $nonce);
        self::assertStringContainsString("'nonce-".$nonce."'", (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));
    }

    /**
     * The test application declares no global form theme, like a site that styles its own
     * forms field by field: the admin form still shows bordered fields and block labels.
     */
    public function testTheAdminFormIsStyledWithoutAFormThemeFromTheSite(): void
    {
        $this->client->loginUser(new Editor());

        $page = $this->client->request('GET', '/admin/blog/new');

        self::assertStringContainsString('border', (string) $page->filter('#blog_post_title')->attr('class'));
        self::assertStringContainsString('block', (string) $page->filter('label[for=blog_post_title]')->attr('class'));
        self::assertStringContainsString('text-gray-500', (string) $page->filter('#blog_post_slug_help')->attr('class'));
        self::assertStringContainsString('border', (string) $page->filter('#blog_post_content')->attr('class'));
        self::assertStringContainsString('file:', (string) $page->filter('#blog_post_featuredImage')->attr('class'));
        self::assertCount(14, $page->filter('form dl dt'), 'the markdown syntax lists every element the editor accepts');
        self::assertSame('~~texte~~', $page->filter('form dl dd')->last()->text());
    }

    /**
     * A draft is read as its public page will show it, cover and inserted image included,
     * before anyone else can.
     */
    public function testADraftIsPreviewedInThePublicTemplate(): void
    {
        $this->client->loginUser(new Editor());
        $form = $this->client->request('GET', '/admin/blog/new')->selectButton('Enregistrer')->form([
            'blog_post[title]' => 'Brouillon à relire',
            'blog_post[content]' => "## Sous-titre\n\nUn **mot** en gras.",
        ]);
        $form['blog_post[featuredImage]']->upload($this->image(1200, 675));
        $this->client->submit($form);
        $article = $this->article();

        $page = $this->client->request('GET', '/admin/blog/'.$article->getId().'/preview');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
        self::assertSelectorTextContains('[role=status]', 'n\'est pas publié');
        self::assertSelectorTextContains('h1', 'Brouillon à relire');
        self::assertSelectorTextContains('article h2', 'Sous-titre');
        self::assertSelectorTextContains('article strong', 'mot');
        self::assertSelectorNotExists('article time', 'a draft has no publication date to show');
        $cover = (string) $page->filter('article img')->first()->attr('src');
        self::assertSame(sprintf('/admin/blog/%d/files/%d', $article->getId(), $article->getFeaturedImage()?->getId()), $cover);
        $this->client->request('GET', $cover);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->article()->getViewCount(), 'a preview is not a visit');

        $this->client->request('GET', '/blog/brouillon-a-relire');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'the draft stays offline');
    }

    /**
     * The review ends at the bottom of the preview: the article is published from there,
     * without going back to the edit form.
     */
    public function testADraftIsPublishedFromTheEndOfItsPreview(): void
    {
        $this->client->loginUser(new Editor());
        $form = $this->client->request('GET', '/admin/blog/new')->selectButton('Enregistrer')->form([
            'blog_post[title]' => 'Relu jusqu\'au bout',
            'blog_post[content]' => 'Texte.',
        ]);
        $this->client->submit($form);
        $id = $this->article()->getId();

        $page = $this->client->request('GET', '/admin/blog/'.$id.'/preview');
        $panel = $page->filter('section[aria-labelledby=mulertech-blog-publication]');

        self::assertSame('Publication', $panel->filter('h2')->text());
        self::assertCount(1, $panel->nextAll()->filter('nav'), 'the panel follows the article, before the way back to the list');
        self::assertCount(1, $panel->filter('form[action$="/schedule"]'));
        $this->client->submit($panel->selectButton('Publier')->form());

        self::assertResponseRedirects('/admin/blog/'.$id);
        self::assertTrue($this->article()->isPublished());
        $edit = $this->client->followRedirect();
        self::assertStringContainsString('rounded-lg', (string) $edit->selectLink('Voir l\'article')->attr('class'), 'the published article is opened from a button, like its preview');
        $this->client->click($edit->selectLink('Voir l\'article')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Relu jusqu\'au bout');
    }

    public function testThePreviewIsClosedToAnonymousVisitors(): void
    {
        $this->client->loginUser(new Editor());
        $form = $this->client->request('GET', '/admin/blog/new')->selectButton('Enregistrer')->form([
            'blog_post[title]' => 'Secret',
            'blog_post[content]' => 'Texte.',
        ]);
        $this->client->submit($form);
        $id = $this->article()->getId();
        $this->client->restart();

        $this->client->request('GET', '/admin/blog/'.$id.'/preview');

        self::assertFalse($this->client->getResponse()->isSuccessful());
    }

    public function testTheAdminScriptIsServedByTheSiteAssetMapper(): void
    {
        $this->client->loginUser(new Editor());

        $source = (string) $this->client->request('GET', '/admin/blog/new')->filter('script[type=module]')->attr('src');
        self::assertMatchesRegularExpression('#^/assets/@mulertech/blog-bundle/admin-[\w-]+\.js$#', $source);

        $this->client->request('GET', $source);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('data-cover-cropper', (string) $this->client->getInternalResponse()->getContent());
    }

    /**
     * Asked by a script of the page itself, under the nonce of the site's policy: the module
     * arrives after the buttons, and a deletion would leave with no question asked.
     */
    public function testTheConfirmationIsReadyBeforeAnyButtonOfTheEditPage(): void
    {
        $article = $this->publishedWithCover('Illustré');

        $page = $this->client->request('GET', '/admin/blog/'.$article->getId());
        $script = $page->filterXPath('//script[not(@src) and not(@type) and following::form]');

        self::assertCount(1, $page->filter('form[data-mulertech-blog-confirm]'));
        self::assertStringContainsString('mulertechBlogConfirm', $script->text(''));
        self::assertStringContainsString("'nonce-".$script->attr('nonce')."'", (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertStringNotContainsString('mulertechBlogConfirm', (string) file_get_contents(\dirname(__DIR__, 2).'/assets/admin.js'), 'the question would be asked twice');
    }

    /**
     * An article written for longer than the session lasts: the text comes back with the
     * reason, and sending it again saves it.
     */
    public function testAnArticleSentFromAnExpiredPageIsKeptAndExplained(): void
    {
        $this->client->loginUser(new Editor());
        $form = $this->client->request('GET', '/admin/blog/new')->selectButton('Enregistrer')->form([
            'blog_post[title]' => 'Longuement rédigé',
            'blog_post[content]' => 'Un texte à ne pas perdre.',
            'blog_post[_token]' => 'expired',
        ]);

        $page = $this->client->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form[name=blog_post]', 'Le jeton CSRF est invalide');
        self::assertSame('Un texte à ne pas perdre.', $page->filter('#blog_post_content')->text());

        $this->client->submit($page->selectButton('Enregistrer')->form());
        self::assertResponseRedirects();
        self::assertSame('Longuement rédigé', $this->article()->getTitle());
    }

    /**
     * A site rewords a label in its own translations, without touching the templates.
     */
    public function testTheSiteLabelsTakePrecedenceOverTheBundleOnes(): void
    {
        $page = $this->client->request('GET', '/blog');

        self::assertSame('Les articles d\'Exemple sur le développement web.', $page->filter('meta[property="og:description"]')->attr('content'));
        self::assertSame('Rechercher', $page->filter('form[role=search] button')->text(), 'the labels it leaves alone come from the bundle');
    }

    private function publishedWithCover(string $title): Article
    {
        $this->client->loginUser(new Editor());
        $form = $this->client->request('GET', '/admin/blog/new')->selectButton('Enregistrer')->form([
            'blog_post[title]' => $title,
            'blog_post[content]' => 'Texte.',
        ]);
        $form['blog_post[featuredImage]']->upload($this->image(1200, 675));
        $this->client->submit($form);
        $this->client->followRedirect();
        $this->client->submit($this->client->getCrawler()->selectButton('Publier')->form());

        return $this->article();
    }

    private function article(): Article
    {
        $this->entityManager->clear();
        $articles = $this->entityManager->getRepository(Article::class)->findAll();
        self::assertCount(1, $articles);

        return $articles[0];
    }

    private function image(int $width, int $height): string
    {
        \assert($width > 0 && $height > 0);
        $path = sys_get_temp_dir().'/mulertech_blog_upload_'.uniqid().'.png';
        imagepng(imagecreatetruecolor($width, $height), $path);

        return $path;
    }
}
