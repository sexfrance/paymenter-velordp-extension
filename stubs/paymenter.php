<?php

// Declarations of the Paymenter and Laravel classes and functions the
// extension uses, for PHPStan only. Paymenter provides the real ones at run
// time. Deliberately loose (mixed): they exist so the analysis can check the
// extension's own code, not Laravel's.

namespace App\Attributes {
    #[\Attribute(\Attribute::TARGET_CLASS)]
    class ExtensionMeta
    {
        public function __construct(
            public string $name,
            public string $description,
            public string $version,
            public string $author,
            public string $url = '',
            public string $icon = '',
            public string $extensionId = 'unknown',
        ) {}
    }
}

namespace App\Classes\Extension {
    class Extension
    {
        /** @param array<string, mixed> $config */
        public function __construct(public $config = []) {}

        /** @return mixed */
        public function config($key)
        {
            return $this->config[$key] ?? null;
        }

        /** @return array<int, array<string, mixed>> */
        public function getConfig($values = [])
        {
            return [];
        }

        public function boot() {}
    }

    class Server extends Extension {}
}

namespace App\Models {
    class Model
    {
        /** @return mixed */
        public static function where(...$args)
        {
        }

        /** @return static|null */
        public static function find($id)
        {
            return null;
        }

        /** @return mixed */
        public static function whereHas(string $relation, ?callable $callback = null)
        {
        }
    }

    class Service extends Model
    {
        public const STATUS_PENDING = 'pending';
        public const STATUS_ACTIVE = 'active';
        public const STATUS_CANCELLED = 'cancelled';
        public const STATUS_SUSPENDED = 'suspended';

        public int $id = 0;
        public int $user_id = 0;
        public string $status = '';
        public ?Product $product = null;
        public ?Plan $plan = null;
        public ?User $user = null;

        /** @return mixed */
        public function properties()
        {
        }
    }

    class Product extends Model
    {
        public ?Server $server = null;
        /** @var mixed */
        public $settings;
    }

    class Server extends Model
    {
        public string $extension = '';
        /** @var mixed */
        public $settings;
    }

    class Plan extends Model
    {
        public string $type = '';
        public string $billing_unit = '';
        public int $billing_period = 0;
    }

    class User extends Model
    {
        public int $id = 0;
        public ?string $first_name = null;
        public ?string $last_name = null;

        public function cannot(string $ability, mixed $arguments = []): bool
        {
            return true;
        }
    }

    class Invoice extends Model
    {
        public int $id = 0;
        /** @var mixed */
        public $created_at;
        /** @var iterable<mixed> */
        public $items = [];
    }
}

namespace App\Helpers {
    class ExtensionHelper
    {
        /** @return array<string, mixed> */
        public static function settingsToArray($settings)
        {
            return [];
        }
    }
}

namespace App\Events\Invoice {
    class Paid
    {
        public function __construct(public \App\Models\Invoice $invoice) {}
    }
}

namespace Illuminate\Http {
    class Request
    {
        /** @return \App\Models\User|null */
        public function user()
        {
            return null;
        }

        /** @return mixed */
        public function input(string $key, mixed $default = null)
        {
        }

        public function boolean(string $key): bool
        {
            return false;
        }

        /** @return string|null */
        public function header(string $key)
        {
            return null;
        }

        /** @return string */
        public function getContent()
        {
            return '';
        }
    }
}

namespace Illuminate\Http\Client {
    class ConnectionException extends \Exception {}
}

namespace Illuminate\Support\Facades {
    class Facade
    {
        /** @return mixed */
        public static function __callStatic(string $method, array $args)
        {
        }
    }

    /** @method static mixed withHeaders(array $headers) */
    class Http extends Facade {}

    /**
     * @method static mixed post(string $uri, mixed $action)
     * @method static mixed middleware(mixed $middleware)
     */
    class Route extends Facade {}

    /** @method static void addNamespace(string $namespace, string $hints) */
    class View extends Facade {}

    /** @method static void listen(mixed $events, mixed $listener = null) */
    class Event extends Facade {}

    /**
     * @method static void debug(string $message, array $context = [])
     * @method static void info(string $message, array $context = [])
     * @method static void warning(string $message, array $context = [])
     * @method static void error(string $message, array $context = [])
     */
    class Log extends Facade {}

    /**
     * @method static string encryptString(string $value)
     * @method static string decryptString(string $payload)
     */
    class Crypt extends Facade {}

    /**
     * @method static mixed get(string $key, mixed $default = null)
     * @method static bool put(string $key, mixed $value, mixed $ttl = null)
     * @method static bool add(string $key, mixed $value, mixed $ttl = null)
     * @method static bool forget(string $key)
     */
    class Cache extends Facade {}
}

namespace Illuminate\Contracts\Queue {
    interface ShouldQueue {}
}

namespace Illuminate\Foundation\Bus {
    trait Dispatchable
    {
        /** @return mixed */
        public static function dispatch(...$arguments)
        {
        }
    }
}

namespace Illuminate\Bus {
    trait Queueable {}
}

namespace Illuminate\Queue {
    trait InteractsWithQueue {}
    trait SerializesModels {}
}

namespace {
    /** @return mixed */
    function view(?string $view = null, array $data = [])
    {
    }

    /** @return mixed */
    function redirect(?string $to = null)
    {
    }

    /** @return mixed */
    function response(mixed $content = '', int $status = 200)
    {
    }

    /** @return mixed */
    function now()
    {
    }

    /** @return mixed */
    function session(mixed $key = null, mixed $default = null)
    {
    }

    /** @return mixed */
    function config(mixed $key = null, mixed $default = null)
    {
    }

    /** @return never */
    function abort(int $code, string $message = '')
    {
        throw new \RuntimeException($message);
    }
}
