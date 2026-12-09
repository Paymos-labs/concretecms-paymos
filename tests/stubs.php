<?php

declare(strict_types=1);

namespace {
    if (!defined('C5_EXECUTE')) {
        define('C5_EXECUTE', true);
    }

    if (!function_exists('t')) {
        /**
         * @param mixed ...$args
         */
        function t(string $text, ...$args): string
        {
            return $args === [] ? $text : vsprintf($text, $args);
        }
    }

    if (!function_exists('h')) {
        function h($input): string
        {
            return htmlspecialchars((string) $input, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
    }
}

namespace Symfony\Component\EventDispatcher {
    interface EventDispatcherInterface
    {
        public function dispatch(object $event, ?string $eventName = null): object;
    }

    class GenericEvent
    {
        /** @var mixed */
        private $subject;
        /** @var array<string, mixed> */
        private array $arguments;

        /**
         * @param mixed $subject
         * @param array<string, mixed> $arguments
         */
        public function __construct($subject = null, array $arguments = [])
        {
            $this->subject = $subject;
            $this->arguments = $arguments;
        }

        /**
         * @return mixed
         */
        public function getSubject()
        {
            return $this->subject;
        }

        /**
         * @return mixed
         */
        public function getArgument(string $key)
        {
            return $this->arguments[$key] ?? null;
        }

        /**
         * @return array<string, mixed>
         */
        public function getArguments(): array
        {
            return $this->arguments;
        }
    }
}

namespace Symfony\Component\HttpFoundation {
    use RuntimeException;

    /**
     * Mimics Symfony 5/6 InputBag::get() rejecting non-scalar array values.
     */
    class ParameterBag
    {
        /** @var array<string, mixed> */
        private array $params;

        /**
         * @param array<string, mixed> $params
         */
        public function __construct(array $params = [])
        {
            $this->params = $params;
        }

        /**
         * @param mixed $default
         * @return mixed
         */
        public function get(string $key, $default = null)
        {
            $value = array_key_exists($key, $this->params) ? $this->params[$key] : $default;
            if ($value !== null && !is_scalar($value)) {
                throw new RuntimeException("InputBag::get() cannot return non-scalar value for '{$key}'.");
            }
            return $value;
        }

        /**
         * @return array<string, mixed>
         */
        public function all(): array
        {
            return $this->params;
        }
    }

    class HeaderBag
    {
        /** @var array<string, string> */
        private array $headers = [];

        /**
         * @param array<string, string> $headers
         */
        public function __construct(array $headers = [])
        {
            foreach ($headers as $k => $v) {
                $this->headers[strtolower($k)] = $v;
            }
        }

        public function has(string $key): bool
        {
            return array_key_exists(strtolower($key), $this->headers);
        }

        public function get(string $key, ?string $default = null): ?string
        {
            $lk = strtolower($key);
            return array_key_exists($lk, $this->headers) ? $this->headers[$lk] : $default;
        }

        public function set(string $key, string $value): void
        {
            $this->headers[strtolower($key)] = $value;
        }

        /**
         * @return array<string, string>
         */
        public function all(): array
        {
            return $this->headers;
        }
    }

    class Request
    {
        public ParameterBag $request;
        public HeaderBag $headers;
        private string $method;
        /** @var string|resource */
        private $content;
        private string $httpHost;

        /**
         * @param array<string, mixed> $post
         * @param array<string, string> $headers
         * @param string|resource $content
         */
        public function __construct(
            string $method = 'GET',
            array $post = [],
            array $headers = [],
            $content = '',
            string $httpHost = 'store.example.com'
        ) {
            $this->method = strtoupper($method);
            $this->request = new ParameterBag($post);
            $this->headers = new HeaderBag($headers);
            $this->content = $content;
            $this->httpHost = $httpHost;
        }

        public function getMethod(): string
        {
            return $this->method;
        }

        /**
         * @return string|resource
         */
        public function getContent(bool $asResource = false)
        {
            if ($asResource) {
                if (is_resource($this->content)) {
                    return $this->content;
                }
                $stream = fopen('php://memory', 'r+b');
                if ($stream === false) {
                    return '';
                }
                fwrite($stream, (string) $this->content);
                rewind($stream);
                return $stream;
            }

            if (is_resource($this->content)) {
                rewind($this->content);
                return (string) stream_get_contents($this->content);
            }

            return (string) $this->content;
        }

        public function getHttpHost(): string
        {
            return $this->httpHost;
        }
    }

    class Response
    {
        protected string $content;
        protected int $statusCode;
        public HeaderBag $headers;

        /**
         * @param array<string, string> $headers
         */
        public function __construct(string $content = '', int $status = 200, array $headers = [])
        {
            $this->content = $content;
            $this->statusCode = $status;
            $this->headers = new HeaderBag($headers);
        }

        public function getContent(): string
        {
            return $this->content;
        }

        public function getStatusCode(): int
        {
            return $this->statusCode;
        }
    }

    class JsonResponse extends Response
    {
        public const DEFAULT_ENCODING_OPTIONS = 15;

        /** @var mixed */
        public $data;

        private int $encodingOptions = self::DEFAULT_ENCODING_OPTIONS;

        /**
         * @param mixed $data
         * @param array<string, string> $headers
         */
        public function __construct($data = null, int $status = 200, array $headers = [])
        {
            $this->data = $data;
            parent::__construct('', $status, $headers);
            if (!$this->headers->has('Content-Type') || $this->headers->get('Content-Type') === 'text/javascript') {
                $this->headers->set('Content-Type', 'application/json');
            }
            $this->content = (string) json_encode($data, $this->encodingOptions);
        }

        public function getEncodingOptions(): int
        {
            return $this->encodingOptions;
        }

        public function setEncodingOptions(int $encodingOptions): self
        {
            $this->encodingOptions = $encodingOptions;
            $this->content = (string) json_encode($this->data, $this->encodingOptions);
            if (!$this->headers->has('Content-Type') || $this->headers->get('Content-Type') === 'text/javascript') {
                $this->headers->set('Content-Type', 'application/json');
            }
            return $this;
        }
    }

    class RedirectResponse extends Response
    {
        private string $targetUrl;

        /**
         * @param array<string, string> $headers
         */
        public function __construct(string $url, int $status = 302, array $headers = [])
        {
            $this->targetUrl = $url;
            $headers['Location'] = $url;
            parent::__construct('', $status, $headers);
        }

        public function getTargetUrl(): string
        {
            return $this->targetUrl;
        }
    }
}

namespace Concrete\Core\Error\ErrorList {
    class ErrorList
    {
        /** @var list<string> */
        private array $errors = [];

        public function add(string $message): void
        {
            $this->errors[] = $message;
        }

        public function has(): bool
        {
            return $this->errors !== [];
        }

        /**
         * @return list<string>
         */
        public function getList(): array
        {
            return $this->errors;
        }
    }
}

namespace Concrete\Core\Validation\CSRF {
    class Token
    {
        public string $expectedToken = 'valid-concrete-csrf-token';
        public bool $forceValid = true;

        public function validate(string $action = '', ?string $token = null): bool
        {
            if (!$this->forceValid) {
                return false;
            }
            return $token === $this->expectedToken && $action !== '';
        }

        public function output(string $action = '', bool $return = false): ?string
        {
            $html = '<input type="hidden" name="ccm_token" value="' . h($this->expectedToken) . '">';
            if ($return) {
                return $html;
            }
            echo $html;
            return null;
        }

        public function getErrorMessage(): string
        {
            return 'Invalid form token. Please reload and try again.';
        }
    }
}

namespace Concrete\Core\Controller {
    use Symfony\Component\HttpFoundation\Request;

    class Controller
    {
        /** @var mixed */
        protected $app;
        protected Request $request;

        /**
         * @param mixed $app
         */
        public function __construct($app = null, ?Request $request = null)
        {
            $this->app = $app;
            $this->request = $request ?? new Request();
        }
    }
}

namespace Concrete\Core\Page {
    class Page
    {
        /** @var array<string, Page> */
        public static array $registry = [];

        public string $path;
        public string $name = '';
        public string $description = '';
        public bool $editMode = false;
        public bool $errorState = false;

        public function __construct(string $path = '/', bool $errorState = false)
        {
            $this->path = $path;
            $this->errorState = $errorState;
        }

        public static function getByPath(string $path): ?Page
        {
            return self::$registry[$path] ?? new Page($path, true);
        }

        public function isError(): bool
        {
            return $this->errorState;
        }

        public function isEditMode(): bool
        {
            return $this->editMode;
        }

        /**
         * @param array<string, mixed> $meta
         */
        public function update(array $meta): void
        {
            if (isset($meta['cName'])) {
                $this->name = (string) $meta['cName'];
            }
            if (isset($meta['cDescription'])) {
                $this->description = (string) $meta['cDescription'];
            }
        }
    }

    class Single
    {
        /** @var list<string> */
        public static array $added = [];

        /**
         * @param mixed $pkg
         */
        public static function add(string $path, $pkg = null): Page
        {
            self::$added[] = $path;
            $page = new Page($path, false);
            Page::$registry[$path] = $page;
            return $page;
        }
    }
}

namespace Concrete\Core\Block\BlockType {
    class BlockType
    {
        /** @var array<string, self> */
        public static array $installed = [];

        public string $handle;

        public function __construct(string $handle)
        {
            $this->handle = $handle;
        }

        public static function getByHandle(string $handle): ?self
        {
            return self::$installed[$handle] ?? null;
        }

        /**
         * @param mixed $pkg
         */
        public static function installBlockType(string $handle, $pkg = null): self
        {
            $bt = new self($handle);
            self::$installed[$handle] = $bt;
            return $bt;
        }
    }
}

namespace Concrete\Core\Block {
    use Concrete\Core\Page\Page;

    class BlockController
    {
        /** @var mixed */
        protected $app;
        protected ?Page $collectionObject = null;
        /** @var array<string, mixed> */
        public array $viewVars = [];
        /** @var array<string, mixed>|null */
        public ?array $savedData = null;

        /**
         * @param mixed $app
         */
        public function __construct($app = null)
        {
            $this->app = $app;
        }

        public function setCollectionObject(?Page $page): void
        {
            $this->collectionObject = $page;
        }

        public function getCollectionObject(): ?Page
        {
            return $this->collectionObject;
        }

        /**
         * @param mixed $value
         */
        public function set(string $key, $value): void
        {
            $this->viewVars[$key] = $value;
        }

        /**
         * @param array<string, mixed> $args
         */
        public function save($args): void
        {
            $this->savedData = $args;
        }
    }
}

namespace Concrete\Core\Page\Controller {
    use Concrete\Core\Error\ErrorList\ErrorList;
    use Concrete\Core\Validation\CSRF\Token;
    use Symfony\Component\HttpFoundation\RedirectResponse;
    use Symfony\Component\HttpFoundation\Request;

    class DashboardPageController
    {
        /** @var mixed */
        protected $app;
        protected Request $request;
        public ErrorList $error;
        public Token $token;
        /** @var array<string, mixed> */
        public array $viewVars = [];
        /** @var array<string, string> */
        public array $flashes = [];

        /**
         * @param mixed $app
         */
        public function __construct($app = null, ?Request $request = null, ?Token $token = null)
        {
            $this->app = $app;
            $this->request = $request ?? new Request();
            $this->error = new ErrorList();
            $this->token = $token ?? new Token();
        }

        /**
         * @param mixed $value
         */
        public function set(string $key, $value): void
        {
            $this->viewVars[$key] = $value;
        }

        public function flash(string $key, string $message): void
        {
            $this->flashes[$key] = $message;
        }

        public function buildRedirect(string $path, int $code = 302): RedirectResponse
        {
            return new RedirectResponse($path, $code);
        }
    }
}

namespace Concrete\Core\Package {
    class Package
    {
        /** @var mixed */
        protected $app;
        protected $pkgHandle = '';
        protected $appVersionRequired = '';
        protected $pkgVersion = '';
        protected $pkgAutoloaderMapCoreExtensions = false;
        /** @var array<string, string> */
        protected $pkgAutoloaderRegistries = [];
        public bool $parentUninstalled = false;

        /**
         * @param mixed $app
         */
        public function __construct($app = null)
        {
            $this->app = $app;
        }

        public function getPackageHandle(): string
        {
            return (string) $this->pkgHandle;
        }

        public function getApplicationVersionRequired(): string
        {
            return (string) $this->appVersionRequired;
        }

        public function getPackageVersion(): string
        {
            return (string) $this->pkgVersion;
        }

        /**
         * @return array<string, string>
         */
        public function getPackageAutoloaderRegistries(): array
        {
            return $this->pkgAutoloaderRegistries;
        }

        public function install()
        {
            return $this;
        }

        public function upgrade(): void
        {
        }

        public function uninstall(): void
        {
            $this->parentUninstalled = true;
        }
    }
}
