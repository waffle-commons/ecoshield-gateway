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
use Waffle\Commons\HttpClient\Resilience\CircuitObservers;
use Waffle\Commons\Log\StreamLogger;
use Waffle\Commons\Pipeline\CoreRoutingMiddleware;
use Waffle\Commons\Pipeline\Middleware\SecureHeadersMiddleware;
use Waffle\Commons\Pipeline\MiddlewareStack;
use Waffle\Commons\Routing\Router;
use Waffle\Commons\Security\Container\SecureContainer;
use Waffle\Commons\Security\Middleware\SecurityMiddleware;
use Waffle\Commons\Security\Security;
use Waffle\Commons\Telemetry\Middleware\TracingMiddleware;

/**
 * Assemblage de la passerelle.
 *
 * Volontairement plus courte que la fabrique du squelette : une passerelle n'a
 * ni sessions, ni CSRF, ni pont d'authentification. Ce qu'elle a — un client
 * amont résilient, un limiteur de débit, un cache, le pool des routes reprises,
 * les sondes et les métriques, un routeur, un pipeline — est ici, et rien d'autre.
 * Chaque service câblé correspond à une phrase du README.
 *
 * L'assemblage tient en trois étapes : le conteneur et ses services
 * (`buildContainer`), le pipeline (`buildMiddleware`), puis le kernel qui les
 * réunit (`buildKernel`). Ce qu'elles partagent — la configuration, le journal,
 * les fabriques PSR-17, le cache, le contexte de sécurité, le pool, les
 * métriques — est construit une seule fois, par le constructeur.
 */
final readonly class AppKernelFactory
{
    /** Le dossier de configuration, sous la racine de l'application. */
    private const string CONFIG_DIR = 'config';

    /**
     * L'entrée du registre qui porte la racine jusqu'à `waffle.paths.root`
     * (config/app.yaml), où le kernel du framework la lit : aucune constante
     * globale n'est nécessaire. La fabrique l'écrit elle-même, par-dessus toute
     * valeur du même nom venue du `.env` ou de l'environnement.
     */
    private const string ROOT_ENTRY = 'ECOSHIELD_ROOT';

    private ConfigInterface $config;

    private LoggerInterface $logger;

    private ResponseFactory $responseFactory;

    private StreamFactory $streamFactory;

    private CacheInterface $cache;

    private AnonymousSecurityContext $securityContext;

    private RelationalConnectionPoolInterface $pool;

    private ObservabilityFactory $observability;

    /**
     * @param array<string, string> $envRegistry
     */
    private function __construct(
        private string $root,
        array $envRegistry,
        private string $env,
        private bool $debug,
    ) {
        $this->config = new Config(configDir: $root . DIRECTORY_SEPARATOR . self::CONFIG_DIR, environment: $env, env: [
            ...$envRegistry,
            self::ROOT_ENTRY => $root,
        ]);

        // Le journal sert dès le client amont : le disjoncteur y signale une panne
        // de son stockage (il laisse alors passer). Enregistré, il parvient aussi
        // aux routes reprises, qui y consignent une base indisponible.
        $this->logger = new StreamLogger();
        $this->responseFactory = new ResponseFactory();
        $this->streamFactory = new StreamFactory();
        $this->cache = new CacheFactory()->create(
            $this->config->getString('waffle.cache.adapter') ?? 'array',
            self::cacheOptions($this->config, $root),
        );
        $this->securityContext = new AnonymousSecurityContext();

        // La base des routes reprises : construite systématiquement, ouverte jamais. Le
        // pool est paresseux, donc une passerelle sans `DB_HOST` ne paie rien pour cette
        // ligne et se comporte exactement comme avant. Voir ConnectionPoolFactory.
        $this->pool = ConnectionPoolFactory::create($this->config);
        $this->observability = new ObservabilityFactory(
            $this->config,
            $this->logger,
            $this->responseFactory,
            $this->streamFactory,
            ObservabilityFactory::sharedStore(),
        );
    }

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
        // Le refus précède tout assemblage : rien n'est construit pour un
        // environnement qui ne démarrera pas.
        if ($debug && self::isProduction($env)) {
            throw new RuntimeException(
                'APP_DEBUG may be on only with APP_ENV=dev or test: detailed error traces would expose internals. '
                . 'Set APP_DEBUG=false (or 0) for this environment.',
            );
        }

        return new self($root, $envRegistry, $env, $debug)->buildKernel();
    }

    /**
     * Toute valeur d'APP_ENV autre que dev ou test compte comme une production,
     * le banc compris : une faute de frappe ne désarme aucune protection. Le
     * debug y est refusé — les traces d'erreur détaillées exposeraient
     * l'intérieur de la passerelle —, et la liste des hôtes ne peut y être vide.
     */
    private static function isProduction(string $env): bool
    {
        return !in_array($env, [Constant::ENV_DEV, Constant::ENV_TEST], true);
    }

    /** Le kernel : le conteneur sécurisé, le pipeline, la configuration et le journal. */
    private function buildKernel(): KernelInterface
    {
        $security = new Security($this->config);
        $container = new SecureContainer($this->buildContainer(), $security, $this->securityContext);

        return new Kernel(
            config: $this->config,
            container: $container,
            security: $security,
            middlewareStack: $this->buildMiddleware($container),
            logger: $this->logger,
        );
    }

    /** Le conteneur, et chaque service que les contrôleurs et le pipeline y trouvent. */
    private function buildContainer(): Container
    {
        $container = new Container(strictComplianceScan: $this->env === Constant::ENV_DEV);

        // --- PSR-17, configuration, journal ---------------------------------
        $requestFactory = new RequestFactory();
        $container->set(ResponseFactoryInterface::class, $this->responseFactory);
        $container->set(StreamFactoryInterface::class, $this->streamFactory);
        $container->set(RequestFactoryInterface::class, $requestFactory);
        $container->set(ConfigInterface::class, $this->config);
        $container->set(LoggerInterface::class, $this->logger);

        // --- Le client amont --------------------------------------------------
        // Délais bornés, reprises des seules méthodes idempotentes, disjoncteur
        // partagé dans Redis (NET-02/03) : voir UpstreamClientFactory.
        //
        // La destination est FIXÉE par l'exploitant (`gateway.upstream`), jamais
        // par le client — ProxyController ne reprend du message entrant que le
        // chemin et la query. Le garde SSRF du client exempte cet amont, et lui
        // seul : `http://legacy:80` n'est pas routable publiquement, et c'est
        // précisément la raison d'être d'une passerelle.
        $upstream = new UriFactory()->createUri($this->config->getString('gateway.upstream') ?? 'http://legacy:80');
        $client = UpstreamClientFactory::create(
            $this->config,
            $upstream,
            $this->responseFactory,
            $this->streamFactory,
            new CircuitObservers(metrics: $this->observability->metrics, logger: $this->logger),
        );

        // La piste X-Forwarded-For ne garde la chaîne reçue que d'un proxy de
        // confiance (`gateway.trusted_proxies`, la liste qu'utilise le limiteur) :
        // de tout autre pair, l'amont ne reçoit que ce pair. Voir ForwardedHeaders.
        $container->set(
            ProxyController::class,
            new ProxyController(
                client: $client,
                requestFactory: $requestFactory,
                upstream: $upstream,
                forwarded: new ForwardedHeaders(RateLimitFactory::trustedProxies($this->config)),
            ),
        );

        // --- Le Shield --------------------------------------------------------
        $container->set(CacheInterface::class, $this->cache);
        $container->set(
            ResponseCache::class,
            new ResponseCache(
                cache: $this->cache,
                streams: $this->streamFactory,
                ttlSeconds: $this->config->getInt('gateway.shield.ttl') ?? ResponseCache::DEFAULT_TTL_SECONDS,
                maxBodyBytes: $this->config->getInt('gateway.shield.max_body_bytes')
                ?? ResponseCache::DEFAULT_MAX_BODY_BYTES,
                logger: $this->logger,
                metrics: $this->observability->metrics,
            ),
        );

        // --- La base des routes reprises --------------------------------------
        $container->set(RelationalConnectionPoolInterface::class, $this->pool);

        // --- Sécurité, contrôleur attrape-tout --------------------------------
        $container->set(SecurityContextInterface::class, $this->securityContext);

        // Le contrôleur attrape-tout est résolu par le conteneur : ses
        // collaborateurs (proxy + shield) sont déjà enregistrés ci-dessus.
        $container->set(GatewayController::class, new GatewayController());

        return $container;
    }

    /** Le pipeline, dans l'ordre où une requête le traverse. */
    private function buildMiddleware(SecureContainer $container): MiddlewareStack
    {
        $stack = new MiddlewareStack();
        $limits = new RateLimitFactory(
            $this->config,
            $this->securityContext,
            $this->responseFactory,
            $this->logger,
            $this->observability->metrics,
        );

        // Prepend : il doit envelopper tout ce qui suit, y compris le routage.
        $errorHandler = new ErrorHandlerMiddleware(
            renderer: new JsonErrorRenderer($this->responseFactory, $this->debug),
            logger: $this->logger,
        );
        $stack->prepend(middleware: $errorHandler);

        $this->mountObservability($stack, $limits);

        // Le même gestionnaire d'erreurs, juste à l'intérieur du comptage : une
        // exception (400 d'hôte, 502 du monolithe…) y devient la réponse que reçoit le
        // client, et c'est ce statut qui est compté. Sans lui, elle traverserait le
        // compteur et compterait pour un 500. Celui du dehors garde les pannes des
        // middlewares qui le précèdent.
        $stack->add(middleware: $errorHandler);

        // Le contrôle d'hôte, en tête du trafic : vide, l'allow-list ne le désactive
        // qu'en développement. Voir TrustedHostFactory.
        $stack->add(middleware: TrustedHostFactory::middleware($this->config, self::isProduction($this->env)));

        // Limitation de débit de TOUT le trafic (NET-01) : après le contrôle
        // d'hôte, pour qu'un Host forgé ne consomme aucun jeton, et avant le
        // routage — un client au-delà de son quota n'atteint ni le Shield, ni la
        // base, ni le monolithe. Voir RateLimitFactory.
        $rateLimit = $limits->traffic();
        if ($rateLimit !== null) {
            $stack->add(middleware: $rateLimit);
        }

        $controllersPath = $this->config->getString('waffle.paths.controllers') ?? throw new RuntimeException(
            'Missing "waffle.paths.controllers" in config/app.yaml.',
        );

        $router = new Router($this->root . DIRECTORY_SEPARATOR . $controllersPath);
        $router->boot(container: $container);

        $stack->add(middleware: new CoreRoutingMiddleware($router, $this->responseFactory));
        $stack->add(middleware: new SecurityMiddleware(
            secureContainer: $container,
            logger: $this->logger,
            clientIp: RateLimitFactory::clientIp($this->config),
        ));
        $stack->add(middleware: new SecureHeadersMiddleware());

        return $stack;
    }

    /**
     * Ce que la passerelle dit d'elle-même, puis le comptage du trafic.
     *
     * Les sondes et la page des métriques passent avant le contrôle d'hôte — une sonde
     * Kubernetes porte l'adresse du pod en Host —, avant le quota, et avant le
     * comptage : elles ne sont pas du trafic, et ne partent jamais vers le monolithe.
     */
    private function mountObservability(MiddlewareStack $stack, RateLimitFactory $limits): void
    {
        $metrics = $this->observability->metrics;
        $stack->add(middleware: $this->observability->metricsPage());

        // `/readyz` ne coûte rien tant qu'aucune dépendance n'est indispensable, et ne doit
        // alors pas dépendre de Redis, où vivent les seaux.
        $probeLimit = HealthFactory::required($this->config) === [] ? null : $limits->readiness();
        if ($probeLimit !== null) {
            $stack->add(middleware: $probeLimit);
        }

        $stack->add(middleware: $this->observability->probes(HealthFactory::readiness(
            $this->config,
            $this->pool,
            $this->cache,
            $metrics,
        )));
        $stack->add(middleware: new TracingMiddleware(metrics: $metrics));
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
