<?php

declare(strict_types=1);

namespace App\Factory;

use App\Controller\GatewayController;
use App\Kernel;
use App\Proxy\ForwardedHeaders;
use App\Proxy\ProxyController;
use App\Security\AnonymousSecurityContext;
use App\Shield\ResponseCache;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Waffle\Commons\Cache\Factory\CacheFactory;
use Waffle\Commons\Config\Config;
use Waffle\Commons\Container\Container;
use Waffle\Commons\Contracts\Auth\SecurityContextInterface;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Contracts\Data\Connection\RelationalConnectionPoolInterface;
use Waffle\Commons\ErrorHandler\Middleware\ErrorHandlerMiddleware;
use Waffle\Commons\ErrorHandler\Renderer\JsonErrorRenderer;
use Waffle\Commons\Http\Factory\RequestFactory;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\StreamFactory;
use Waffle\Commons\Http\Factory\UriFactory;
use Waffle\Commons\Log\StreamLogger;
use Waffle\Commons\Pipeline\CoreRoutingMiddleware;
use Waffle\Commons\Pipeline\Middleware\SecureHeadersMiddleware;
use Waffle\Commons\Pipeline\MiddlewareStack;
use Waffle\Commons\Routing\Router;
use Waffle\Commons\Security\Container\SecureContainer;
use Waffle\Commons\Security\Middleware\SecurityMiddleware;
use Waffle\Commons\Security\Security;

/**
 * Assemblage de la passerelle.
 *
 * Volontairement plus courte que la fabrique du squelette : une passerelle n'a
 * ni sessions, ni CSRF, ni pont d'authentification. Ce qu'elle a — un client
 * amont résilient, un limiteur de débit, un cache, le pool des routes reprises,
 * un routeur, un pipeline — est ici, et rien d'autre. Chaque service câblé correspond à une
 * phrase du README.
 */
final class AppKernelFactory
{
    /** Le dossier de configuration, sous la racine de l'application. */
    private const string CONFIG_DIR = 'config';

    /**
     * La fabrique reçoit ce que le contrôleur frontal a déjà établi, et ne relit
     * rien d'ambiant : ni constante globale, ni `.env`, ni environnement du
     * processus. Un test lui passe donc exactement l'environnement qu'il décrit.
     *
     * @param string $root La racine de l'application.
     * @param array<string, string> $envRegistry Le registre d'environnement du
     *        contrôleur frontal : le `.env`, puis l'environnement du processus,
     *        qui l'emporte.
     *
     * @throws RuntimeException Quand le mode debug est demandé hors de dev et de test.
     */
    public static function create(
        string $root,
        array $envRegistry,
        string $env = Constant::ENV_PROD,
        bool $debug = false,
    ): KernelInterface {
        // Toute valeur d'APP_ENV autre que dev ou test compte comme une production,
        // le banc compris : une faute de frappe ne désarme aucune protection. Le
        // debug y est refusé — les traces d'erreur détaillées exposeraient
        // l'intérieur de la passerelle.
        $production = !in_array($env, [Constant::ENV_DEV, Constant::ENV_TEST], true);
        if ($debug && $production) {
            throw new RuntimeException(
                'APP_DEBUG may be on only with APP_ENV=dev or test: detailed error traces would expose internals. '
                . 'Set APP_DEBUG=false (or 0) for this environment.',
            );
        }

        $config = new Config(
            configDir: $root . DIRECTORY_SEPARATOR . self::CONFIG_DIR,
            environment: $env,
            env: $envRegistry,
        );

        $container = new Container(strictComplianceScan: $env === Constant::ENV_DEV);

        // --- PSR-17 -----------------------------------------------------------
        $responseFactory = new ResponseFactory();
        $streamFactory = new StreamFactory();
        $requestFactory = new RequestFactory();
        $container->set(ResponseFactoryInterface::class, $responseFactory);
        $container->set(StreamFactoryInterface::class, $streamFactory);
        $container->set(RequestFactoryInterface::class, $requestFactory);
        $container->set(ConfigInterface::class, $config);

        // Le journal sert dès le client amont : le disjoncteur y signale une panne
        // de son stockage (il laisse alors passer). Enregistré, il parvient aussi
        // aux routes reprises, qui y consignent une base indisponible.
        $logger = new StreamLogger();
        $container->set(LoggerInterface::class, $logger);

        // --- Le client amont --------------------------------------------------
        // Délais bornés, reprises des seules méthodes idempotentes, disjoncteur
        // partagé dans Redis (NET-02/03) : voir UpstreamClientFactory.
        //
        // La destination est FIXÉE par l'exploitant (`gateway.upstream`), jamais
        // par le client — ProxyController ne reprend du message entrant que le
        // chemin et la query. Le garde SSRF du client exempte cet amont, et lui
        // seul : `http://legacy:80` n'est pas routable publiquement, et c'est
        // précisément la raison d'être d'une passerelle.
        $upstream = new UriFactory()->createUri($config->getString('gateway.upstream') ?? 'http://legacy:80');
        $client = UpstreamClientFactory::create($config, $upstream, $responseFactory, $streamFactory, $logger);

        // La piste X-Forwarded-For ne garde la chaîne reçue que d'un proxy de
        // confiance (`gateway.trusted_proxies`, la liste qu'utilise le limiteur) :
        // de tout autre pair, l'amont ne reçoit que ce pair. Voir ForwardedHeaders.
        $container->set(
            ProxyController::class,
            new ProxyController(
                client: $client,
                requestFactory: $requestFactory,
                upstream: $upstream,
                forwarded: new ForwardedHeaders(RateLimitFactory::trustedProxies($config)),
            ),
        );

        // --- Le Shield --------------------------------------------------------
        $cache = new CacheFactory()->create(
            $config->getString('waffle.cache.adapter') ?? 'array',
            self::cacheOptions($config, $root),
        );
        $container->set(CacheInterface::class, $cache);
        $container->set(
            ResponseCache::class,
            new ResponseCache(
                cache: $cache,
                streams: $streamFactory,
                ttlSeconds: $config->getInt('gateway.shield.ttl') ?? ResponseCache::DEFAULT_TTL_SECONDS,
                maxBodyBytes: $config->getInt('gateway.shield.max_body_bytes') ?? ResponseCache::DEFAULT_MAX_BODY_BYTES,
                logger: $logger,
            ),
        );

        // --- La base des routes reprises --------------------------------------
        // Construit systématiquement, ouvert jamais : le pool est paresseux, donc
        // une passerelle sans `DB_HOST` ne paie rien pour cette ligne et se
        // comporte exactement comme avant. Voir ConnectionPoolFactory.
        $container->set(RelationalConnectionPoolInterface::class, ConnectionPoolFactory::create($config));

        // --- Sécurité ---------------------------------------------------------
        $security = new Security($config);
        $securityContext = new AnonymousSecurityContext();
        $container->set(SecurityContextInterface::class, $securityContext);
        $secureContainer = new SecureContainer($container, $security, $securityContext);

        // --- Pipeline ---------------------------------------------------------
        $stack = new MiddlewareStack();

        // Prepend : il doit envelopper tout ce qui suit, y compris le routage.
        $stack->prepend(middleware: new ErrorHandlerMiddleware(
            renderer: new JsonErrorRenderer($responseFactory, $debug),
            logger: $logger,
        ));

        // Le contrôle d'hôte, en tête : vide, l'allow-list ne le désactive qu'en
        // développement. Voir TrustedHostFactory.
        $stack->add(middleware: TrustedHostFactory::middleware($config, $production));

        // Limitation de débit de TOUT le trafic (NET-01) : après le contrôle
        // d'hôte, pour qu'un Host forgé ne consomme aucun jeton, et avant le
        // routage — un client au-delà de son quota n'atteint ni le Shield, ni la
        // base, ni le monolithe. Voir RateLimitFactory.
        $rateLimit = RateLimitFactory::middleware($config, $securityContext, $responseFactory, $logger);
        if ($rateLimit !== null) {
            $stack->add(middleware: $rateLimit);
        }

        $controllersPath = $config->getString('waffle.paths.controllers') ?? throw new RuntimeException(
            'Missing "waffle.paths.controllers" in config/app.yaml.',
        );

        $router = new Router($root . DIRECTORY_SEPARATOR . $controllersPath, $cache);
        $router->boot(container: $secureContainer);

        $stack->add(middleware: new CoreRoutingMiddleware($router, $responseFactory));
        $stack->add(middleware: new SecurityMiddleware(secureContainer: $secureContainer, logger: $logger));
        $stack->add(middleware: new SecureHeadersMiddleware());

        // Le contrôleur attrape-tout est résolu par le conteneur : ses
        // collaborateurs (proxy + shield) sont déjà enregistrés ci-dessus.
        $container->set(GatewayController::class, new GatewayController());

        return new Kernel(
            config: $config,
            container: $secureContainer,
            security: $security,
            middlewareStack: $stack,
            logger: $logger,
        );
    }

    /**
     * @return array<string, string|int>
     */
    private static function cacheOptions(ConfigInterface $config, string $root): array
    {
        return [
            'directory' => $root . '/var/cache/shield',
            'dsn' => $config->getString('waffle.cache.dsn') ?? RedisPoolFactory::DEFAULT_DSN,
            'prefix' => 'ecoshield:',
            'default_ttl' => $config->getInt('gateway.shield.ttl') ?? ResponseCache::DEFAULT_TTL_SECONDS,
        ];
    }
}
