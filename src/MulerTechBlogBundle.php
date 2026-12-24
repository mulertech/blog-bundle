<?php

declare(strict_types=1);

namespace MulerTech\BlogBundle;

use MulerTech\BlogBundle\Controller\BlogAdminController;
use MulerTech\BlogBundle\Controller\BlogController;
use MulerTech\BlogBundle\Controller\BlogFeedController;
use MulerTech\BlogBundle\Controller\BlogFileController;
use MulerTech\BlogBundle\Controller\BlogTermAdminController;
use MulerTech\BlogBundle\Doctrine\BlogPostMetadataListener;
use MulerTech\BlogBundle\Entity\AbstractBlogCategory;
use MulerTech\BlogBundle\Entity\AbstractBlogPost;
use MulerTech\BlogBundle\Entity\AbstractBlogTag;
use MulerTech\BlogBundle\Form\BlogPostType;
use MulerTech\BlogBundle\Form\BlogTermType;
use MulerTech\BlogBundle\Repository\BlogPostRepository;
use MulerTech\BlogBundle\Repository\BlogTermRepository;
use MulerTech\BlogBundle\Seo\BlogPostLlmsSectionProvider;
use MulerTech\BlogBundle\Seo\BlogPostSitemapProvider;
use MulerTech\BlogBundle\Seo\BlogPostSocialCardProvider;
use MulerTech\BlogBundle\Service\BlogMediaManager;
use MulerTech\BlogBundle\Service\BlogPostPublisher;
use MulerTech\BlogBundle\Service\PostUrlGenerator;
use MulerTech\BlogBundle\Service\SlugGenerator;
use MulerTech\BlogBundle\Service\ViewCounter;
use MulerTech\BlogBundle\Twig\BlogExtension;
use MulerTech\CspBundle\CspNonceGenerator;
use MulerTech\FileBundle\Image\WebpConverter;
use MulerTech\FileBundle\Model\FileUploaderInterface;
use MulerTech\FileBundle\Service\FileManagerInterface;
use MulerTech\SeoBundle\Service\MetaTagService;
use MulerTech\SeoBundle\Service\SocialCardService;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Form\FormTypeInterface;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class MulerTechBlogBundle extends AbstractBundle
{
    protected string $extensionAlias = 'mulertech_blog';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('post_class')
                    ->isRequired()
                    ->cannotBeEmpty()
                    ->info('The site\'s blog post entity, extending '.AbstractBlogPost::class)
                    ->validate()
                        ->ifTrue(static fn (mixed $class): bool => !\is_string($class) || !is_subclass_of($class, AbstractBlogPost::class))
                        ->thenInvalid('mulertech_blog.post_class must name the site\'s entity extending '.AbstractBlogPost::class.', got %s.')
                    ->end()
                ->end()
                ->scalarNode('category_class')
                    ->defaultNull()
                    ->info('The site\'s category entity, extending '.AbstractBlogCategory::class.'. Without it, the blog has no categories')
                    ->validate()
                        ->ifTrue(static fn (mixed $class): bool => !\is_string($class) || !is_subclass_of($class, AbstractBlogCategory::class))
                        ->thenInvalid('mulertech_blog.category_class must name the site\'s entity extending '.AbstractBlogCategory::class.', got %s.')
                    ->end()
                ->end()
                ->scalarNode('tag_class')
                    ->defaultNull()
                    ->info('The site\'s tag entity, extending '.AbstractBlogTag::class.'. Without it, the blog has no tags')
                    ->validate()
                        ->ifTrue(static fn (mixed $class): bool => !\is_string($class) || !is_subclass_of($class, AbstractBlogTag::class))
                        ->thenInvalid('mulertech_blog.tag_class must name the site\'s entity extending '.AbstractBlogTag::class.', got %s.')
                    ->end()
                ->end()
                ->scalarNode('public_layout')
                    ->defaultValue('base.html.twig')
                    ->cannotBeEmpty()
                    ->info('Template the public pages extend. They fill its title, seo_meta and body blocks')
                ->end()
                ->scalarNode('admin_layout')
                    ->defaultValue('base.html.twig')
                    ->cannotBeEmpty()
                    ->info('Template the admin pages extend. They fill its title and body blocks, and leave flash messages to it')
                ->end()
                ->scalarNode('admin_role')
                    ->defaultValue('ROLE_ADMIN')
                    ->cannotBeEmpty()
                    ->info('Role every admin action checks, whatever the firewall says')
                ->end()
                ->scalarNode('post_form_type')
                    ->defaultValue(BlogPostType::class)
                    ->info('Form of the admin. A site adding fields gives a type whose getParent() returns '.BlogPostType::class)
                    ->validate()
                        ->ifTrue(static fn (mixed $class): bool => !\is_string($class) || !is_a($class, FormTypeInterface::class, true))
                        ->thenInvalid('mulertech_blog.post_form_type must name a form type, got %s.')
                    ->end()
                ->end()
                ->scalarNode('category_form_type')
                    ->defaultValue(BlogTermType::class)
                    ->info('Form of the categories in the admin. A site adding fields gives a type whose getParent() returns '.BlogTermType::class)
                    ->validate()
                        ->ifTrue(static fn (mixed $class): bool => !\is_string($class) || !is_a($class, FormTypeInterface::class, true))
                        ->thenInvalid('mulertech_blog.category_form_type must name a form type, got %s.')
                    ->end()
                ->end()
                ->scalarNode('tag_form_type')
                    ->defaultValue(BlogTermType::class)
                    ->info('Form of the tags in the admin. A site adding fields gives a type whose getParent() returns '.BlogTermType::class)
                    ->validate()
                        ->ifTrue(static fn (mixed $class): bool => !\is_string($class) || !is_a($class, FormTypeInterface::class, true))
                        ->thenInvalid('mulertech_blog.tag_form_type must name a form type, got %s.')
                    ->end()
                ->end()
                ->booleanNode('excerpt')
                    ->defaultTrue()
                    ->info('An excerpt per article, shown on its card. Off, the column is not mapped and the admin does not ask for it')
                ->end()
                ->booleanNode('ai_label')
                    ->defaultTrue()
                    ->info('The box marking an article as generated by an AI, which shows the label of the European Union (AI Act, article 50 §4). Off, the column is not mapped and the admin does not ask for it')
                ->end()
                ->scalarNode('uploader')
                    ->defaultNull()
                    ->info('Service id of the '.FileUploaderInterface::class.' the files of an article are stored on behalf of, when the admin passes none. Without it, the logged-in user, which must implement that interface: a user whose id is not an integer cannot')
                ->end()
                ->arrayNode('locales')
                    ->info('Languages the articles are written in. With more than one, the admin asks for the language of each article')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                    ->requiresAtLeastOneElement()
                    ->defaultValue(['%kernel.default_locale%'])
                ->end()
            ->end();
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        // Without it Doctrine takes AbstractBlogPost for a plain parent class: the fields still
        // map, but its lifecycle callbacks are lost, and an article is saved without its
        // creation date.
        $builder->prependExtensionConfig('doctrine', [
            'orm' => ['mappings' => ['MulerTechBlogBundle' => [
                'type' => 'attribute',
                'dir' => $this->getPath().'/src/Entity',
                'prefix' => 'MulerTech\\BlogBundle\\Entity',
                'is_bundle' => false,
            ]]],
        ]);

        // The admin script is served by the site's AssetMapper, as `@mulertech/blog-bundle/admin.js`.
        $builder->prependExtensionConfig('framework', [
            'asset_mapper' => ['paths' => [$this->getPath().'/assets' => '@mulertech/blog-bundle']],
        ]);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();

        $services->set('mulertech_blog.doctrine.blog_post_metadata_listener', BlogPostMetadataListener::class)
            ->args([
                '$categoryClass' => $config['category_class'],
                '$tagClass' => $config['tag_class'],
                '$excerpt' => $config['excerpt'],
                '$aiLabel' => $config['ai_label'],
            ])
            ->tag('doctrine.event_listener', ['event' => 'loadClassMetadata']);

        foreach (['category' => 'category_class', 'tag' => 'tag_class'] as $kind => $key) {
            $formType = $config[$kind.'_form_type'];

            $services->set('mulertech_blog.'.$kind.'_repository', BlogTermRepository::class)
                ->args([
                    '$entityManager' => new Reference('doctrine.orm.entity_manager'),
                    '$termClass' => $config[$key],
                    '$configKey' => 'mulertech_blog.'.$key,
                ]);

            $services->set('mulertech_blog.controller.admin_'.$kind, BlogTermAdminController::class)
                ->args([
                    '$terms' => new Reference('mulertech_blog.'.$kind.'_repository'),
                    '$posts' => new Reference('mulertech_blog.repository'),
                    '$kind' => $kind,
                    '$formType' => $formType,
                    '$entityManager' => new Reference('doctrine.orm.entity_manager'),
                    '$formFactory' => new Reference('form.factory'),
                    '$twig' => new Reference('twig'),
                    '$urlGenerator' => new Reference('router'),
                    '$authorizationChecker' => new Reference('security.authorization_checker'),
                    '$csrfTokenManager' => new Reference('security.csrf.token_manager'),
                    '$translator' => new Reference('translator'),
                    '$locales' => $config['locales'],
                    '$adminLayout' => $config['admin_layout'],
                    '$adminRole' => $config['admin_role'],
                ])
                ->tag('controller.service_arguments')
                ->public();
        }

        $services->set('mulertech_blog.repository', BlogPostRepository::class)
            ->args([
                '$entityManager' => new Reference('doctrine.orm.entity_manager'),
                '$postClass' => $config['post_class'],
                '$clock' => new Reference('clock'),
            ]);
        $services->alias(BlogPostRepository::class, 'mulertech_blog.repository');

        $services->set('mulertech_blog.slug_generator', SlugGenerator::class)
            ->args(['$repository' => new Reference('mulertech_blog.repository')]);
        $services->alias(SlugGenerator::class, 'mulertech_blog.slug_generator');

        $services->set('mulertech_blog.publisher', BlogPostPublisher::class)
            ->args([
                '$entityManager' => new Reference('doctrine.orm.entity_manager'),
                '$clock' => new Reference('clock'),
            ]);
        $services->alias(BlogPostPublisher::class, 'mulertech_blog.publisher');

        $services->set('mulertech_blog.view_counter', ViewCounter::class)
            ->args([
                '$entityManager' => new Reference('doctrine.orm.entity_manager'),
                '$requestStack' => new Reference('request_stack'),
            ]);
        $services->alias(ViewCounter::class, 'mulertech_blog.view_counter');

        $services->set('mulertech_blog.controller.blog', BlogController::class)
            ->args([
                '$repository' => new Reference('mulertech_blog.repository'),
                '$categories' => new Reference('mulertech_blog.category_repository'),
                '$tags' => new Reference('mulertech_blog.tag_repository'),
                '$viewCounter' => new Reference('mulertech_blog.view_counter'),
                '$twig' => new Reference('twig'),
                '$metaTagService' => new Reference(MetaTagService::class),
                '$socialCardService' => new Reference(SocialCardService::class),
                '$socialCards' => new Reference('mulertech_blog.seo.social_card_provider'),
                '$urls' => new Reference('mulertech_blog.post_url_generator'),
                '$translator' => new Reference('translator'),
                '$authorizationChecker' => new Reference('security.authorization_checker'),
                '$router' => new Reference('router'),
                '$publicLayout' => $config['public_layout'],
                '$adminRole' => $config['admin_role'],
            ])
            ->tag('controller.service_arguments')
            ->public();

        $services->set('mulertech_blog.media_manager', BlogMediaManager::class)
            ->args([
                '$fileManager' => new Reference(FileManagerInterface::class),
                '$tokenStorage' => new Reference('security.token_storage'),
                '$entityManager' => new Reference('doctrine.orm.entity_manager'),
                '$webpConverter' => new Reference(WebpConverter::class),
                '$configuredUploader' => \is_string($config['uploader']) ? new Reference($config['uploader']) : null,
            ]);
        $services->alias(BlogMediaManager::class, 'mulertech_blog.media_manager');

        $services->set('mulertech_blog.post_url_generator', PostUrlGenerator::class)
            ->args([
                '$urlGenerator' => new Reference('router'),
                '$locales' => $config['locales'],
            ]);
        $services->alias(PostUrlGenerator::class, 'mulertech_blog.post_url_generator');

        $services->set('mulertech_blog.twig_extension', BlogExtension::class)
            ->args([
                '$urlGenerator' => new Reference('router'),
                '$postUrls' => new Reference('mulertech_blog.post_url_generator'),
                '$requestStack' => new Reference('request_stack'),
                '$nonceGenerator' => new Reference(CspNonceGenerator::class, ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
                '$clock' => new Reference('clock'),
            ])
            ->tag('twig.extension');

        $services->set('mulertech_blog.seo.social_card_provider', BlogPostSocialCardProvider::class)
            ->args([
                '$repository' => new Reference('mulertech_blog.repository'),
                '$fileManager' => new Reference(FileManagerInterface::class),
                '$clock' => new Reference('clock'),
            ])
            ->tag('mulertech_seo.social_card_source_provider');

        $services->set('mulertech_blog.seo.sitemap_provider', BlogPostSitemapProvider::class)
            ->args([
                '$repository' => new Reference('mulertech_blog.repository'),
                '$urls' => new Reference('mulertech_blog.post_url_generator'),
            ])
            ->tag('mulertech_seo.sitemap_url_provider');

        $services->set('mulertech_blog.seo.llms_section_provider', BlogPostLlmsSectionProvider::class)
            ->args([
                '$repository' => new Reference('mulertech_blog.repository'),
                '$urls' => new Reference('mulertech_blog.post_url_generator'),
                '$translator' => new Reference('translator'),
            ])
            ->tag('mulertech_seo.llms_section_provider');

        $services->set('mulertech_blog.controller.admin', BlogAdminController::class)
            ->args([
                '$repository' => new Reference('mulertech_blog.repository'),
                '$categories' => new Reference('mulertech_blog.category_repository'),
                '$tags' => new Reference('mulertech_blog.tag_repository'),
                '$entityManager' => new Reference('doctrine.orm.entity_manager'),
                '$mediaManager' => new Reference('mulertech_blog.media_manager'),
                '$publisher' => new Reference('mulertech_blog.publisher'),
                '$slugGenerator' => new Reference('mulertech_blog.slug_generator'),
                '$fileManager' => new Reference(FileManagerInterface::class),
                '$formFactory' => new Reference('form.factory'),
                '$twig' => new Reference('twig'),
                '$urlGenerator' => new Reference('router'),
                '$authorizationChecker' => new Reference('security.authorization_checker'),
                '$csrfTokenManager' => new Reference('security.csrf.token_manager'),
                '$translator' => new Reference('translator'),
                '$postClass' => $config['post_class'],
                '$postFormType' => $config['post_form_type'],
                '$locales' => $config['locales'],
                '$adminLayout' => $config['admin_layout'],
                '$adminRole' => $config['admin_role'],
                '$excerpt' => $config['excerpt'],
                '$aiLabel' => $config['ai_label'],
            ])
            ->tag('controller.service_arguments')
            ->public();

        $services->set('mulertech_blog.controller.feed', BlogFeedController::class)
            ->args([
                '$repository' => new Reference('mulertech_blog.repository'),
                '$urls' => new Reference('mulertech_blog.post_url_generator'),
                '$twig' => new Reference('twig'),
                '$clock' => new Reference('clock'),
            ])
            ->tag('controller.service_arguments')
            ->public();

        $services->set('mulertech_blog.controller.file', BlogFileController::class)
            ->args([
                '$repository' => new Reference('mulertech_blog.repository'),
                '$fileManager' => new Reference(FileManagerInterface::class),
            ])
            ->tag('controller.service_arguments')
            ->public();
    }
}
