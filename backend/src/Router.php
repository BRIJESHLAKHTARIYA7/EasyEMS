<?php

namespace App;

use App\Middleware\ErrorHandler;
use App\Utils\Response;
use Closure;

class Router
{
    private array $routes = [];
    private string $prefix = '';
    private array $groupMiddlewares = [];

    /**
     * Add a GET route
     */
    public function get(string $path, array|Closure $handler, array $middlewares = []): self
    {
        return $this->addRoute('GET', $path, $handler, $middlewares);
    }

    /**
     * Add a POST route
     */
    public function post(string $path, array|Closure $handler, array $middlewares = []): self
    {
        return $this->addRoute('POST', $path, $handler, $middlewares);
    }

    /**
     * Add a PUT route
     */
    public function put(string $path, array|Closure $handler, array $middlewares = []): self
    {
        return $this->addRoute('PUT', $path, $handler, $middlewares);
    }

    /**
     * Add a PATCH route
     */
    public function patch(string $path, array|Closure $handler, array $middlewares = []): self
    {
        return $this->addRoute('PATCH', $path, $handler, $middlewares);
    }

    /**
     * Add a DELETE route
     */
    public function delete(string $path, array|Closure $handler, array $middlewares = []): self
    {
        return $this->addRoute('DELETE', $path, $handler, $middlewares);
    }

    /**
     * Route group with prefix and optional group middlewares
     */
    public function group(string $prefix, Closure $callback, array $middlewares = []): void
    {
        $previousPrefix = $this->prefix;
        $previousMiddlewares = $this->groupMiddlewares;

        $this->prefix = rtrim($previousPrefix, '/') . '/' . trim($prefix, '/');
        $this->groupMiddlewares = array_merge($previousMiddlewares, $middlewares);

        $callback($this);

        $this->prefix = $previousPrefix;
        $this->groupMiddlewares = $previousMiddlewares;
    }

    private function addRoute(string $method, string $path, array|Closure $handler, array $middlewares = []): self
    {
        $fullPath = rtrim($this->prefix, '/') . '/' . trim($path, '/');
        if ($fullPath === '') {
            $fullPath = '/';
        }

        // Convert {param} placeholders to regex named groups
        $pattern = preg_replace('/\{([a-zA-Z0-9_]+)\}/', '(?P<$1>[^/]+)', $fullPath);
        $regex = '#^' . $pattern . '$#';

        $allMiddlewares = array_merge($this->groupMiddlewares, $middlewares);

        $this->routes[] = [
            'method'      => strtoupper($method),
            'path'        => $fullPath,
            'regex'       => $regex,
            'handler'     => $handler,
            'middlewares' => $allMiddlewares,
        ];

        return $this;
    }

    /**
     * Dispatch the current HTTP request
     */
    public function dispatch(): void
    {
        $requestMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        // Handle CORS Preflight
        if ($requestMethod === 'OPTIONS') {
            http_response_code(204);
            exit;
        }

        $requestUri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

        // Strip base subdirectory if hosted under XAMPP (e.g. /easyems/backend/public/api/...)
        if (($apiPos = strpos($requestUri, '/api/')) !== false) {
            $requestUri = substr($requestUri, $apiPos);
        } elseif (($uploadPos = strpos($requestUri, '/uploads/')) !== false) {
            $requestUri = substr($requestUri, $uploadPos);
        } else {
            $scriptDir = dirname($_SERVER['SCRIPT_NAME'] ?? '');
            if ($scriptDir !== '/' && $scriptDir !== '\\' && str_starts_with($requestUri, $scriptDir)) {
                $requestUri = substr($requestUri, strlen($scriptDir));
            }
        }
        $requestUri = '/' . ltrim($requestUri, '/');

        // Normalize trailing slash (unless root /)
        if ($requestUri !== '/' && str_ends_with($requestUri, '/')) {
            $requestUri = rtrim($requestUri, '/');
        }

        $matchedRoute = null;
        $params = [];

        foreach ($this->routes as $route) {
            if ($route['method'] !== $requestMethod) {
                continue;
            }

            if (preg_match($route['regex'], $requestUri, $matches)) {
                $matchedRoute = $route;
                // Extract only named parameters
                foreach ($matches as $key => $value) {
                    if (is_string($key)) {
                        $params[$key] = urldecode($value);
                    }
                }
                break;
            }
        }

        if (!$matchedRoute) {
            ErrorHandler::handleNotFound($requestUri);
            return;
        }

        // Execute route middlewares
        foreach ($matchedRoute['middlewares'] as $middleware) {
            if (is_callable($middleware)) {
                call_user_func($middleware);
            }
        }

        // Execute handler
        $handler = $matchedRoute['handler'];

        if ($handler instanceof Closure) {
            call_user_func_array($handler, [$params]);
            return;
        }

        if (is_array($handler) && count($handler) === 2) {
            [$class, $method] = $handler;
            if (is_string($class)) {
                if (!class_exists($class)) {
                    Response::jsonError("Controller class '{$class}' not found.", 500);
                }
                $controllerInstance = new $class();
            } else {
                $controllerInstance = $class;
            }

            if (!method_exists($controllerInstance, $method)) {
                Response::jsonError("Controller method '{$method}' not found on '{$class}'.", 500);
            }

            call_user_func_array([$controllerInstance, $method], [$params]);
            return;
        }

        Response::jsonError("Invalid route handler configuration.", 500);
    }
}
