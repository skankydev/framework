<?php 
/**
 * Copyright (c) 2025 SCHENCK Simon
 * 
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @license       http://www.opensource.org/licenses/mit-license.php MIT License
 * @copyright     Copyright (c) SCHENCK Simon
 *
 */

namespace SkankyDev\Http;

use SkankyDev\Exception\NotFoundException;
use SkankyDev\Model\Document\StoredFile;
use SkankyDev\View\HtmlView;
use SkankyDev\Utilities\Session;

class Response {

	/**
	 * Types the browser would run as a page (scripts included) if shown inline:
	 * Response::file() always sends them as a download.
	 */
	private const NEVER_INLINE = [
		'text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xml', 'application/xml',
		'text/javascript', 'application/javascript',
	];

	/**
	 * Reason phrases sent in the status line (cf. statusLine()). Codes outside this list get
	 * a generic phrase from their class.
	 */
	private const REASONS = [
		200 => 'OK', 201 => 'Created', 202 => 'Accepted', 204 => 'No Content',
		301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other', 304 => 'Not Modified',
		307 => 'Temporary Redirect', 308 => 'Permanent Redirect',
		400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found',
		405 => 'Method Not Allowed', 409 => 'Conflict', 410 => 'Gone', 413 => 'Content Too Large',
		415 => 'Unsupported Media Type', 419 => 'Page Expired', 422 => 'Unprocessable Content',
		429 => 'Too Many Requests',
		500 => 'Internal Server Error', 502 => 'Bad Gateway', 503 => 'Service Unavailable',
	];

	protected array $headers = [];
	protected string $body = '';
	protected int $statusCode = 200;
	protected bool $built = false;
	/** File sent as the body by send() (cf. Response::file()), streamed instead of $body. */
	protected ?string $filePath = null;

	/**
	 * @param string $viewName dot-notation view name e.g. `module.show`
	 * @param array  $data     variables passed to the view
	 */
	public function __construct(
		protected string $viewName = '',
		protected array $data = []
	) {}

	/**
	 * Response sending a file from the disk: typically a private StoredFile
	 * (UploadedFile::storePrivate()), once the controller has checked who asks for it.
	 * @param StoredFile|string $file     a StoredFile, or the absolute path of a file
	 * @param string|null       $name     name proposed to the browser (default: the original
	 *                                    name of the StoredFile, or the file's basename)
	 * @param bool              $download true to force the download, false to display it in
	 *                                    the browser when it can (image, PDF...)
	 * @throws NotFoundException (code 404) when the file doesn't exist
	 */
	public static function file(StoredFile|string $file, ?string $name = null, bool $download = false): static {
		$stored = $file instanceof StoredFile ? $file : null;
		$path   = $stored ? $stored->fullPath() : $file;
		if (!is_file($path)) {
			throw new NotFoundException("File not found: {$path}", 404);
		}

		$mime = $stored?->mime ?: (mime_content_type($path) ?: 'application/octet-stream');
		$name ??= ($stored?->original_name ?: basename($path));
		$disposition = $download || in_array($mime, self::NEVER_INLINE, true) ? 'attachment' : 'inline';
		// filename : repli ASCII pour les vieux navigateurs, filename* : le vrai nom en UTF-8 (RFC 6266)
		$ascii = str_replace(['"', '\\'], '', preg_replace('/[^\x20-\x7E]/', '_', $name));

		$response = new static();
		$response->filePath = $path;
		$response->built = true;
		return $response
			->header('Content-Type', $mime)
			->header('Content-Length', (string) filesize($path))
			->header('Content-Disposition', "{$disposition}; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($name))
			->header('X-Content-Type-Options', 'nosniff')
			->header('Cache-Control', 'private, no-cache');
	}

	/** Adds or overrides a response header. */
	public function header(string $name, string $value): self {
		$this->headers[$name] = $value;
		return $this;
	}

	/** Sets the HTTP status code. */
	public function status(int $code): self {
		$this->statusCode = $code;
		return $this;
	}
	
	/**
	 * The HTTP status line, reason phrase included (e.g. `HTTP/1.1 419 Page Expired`).
	 */
	public function statusLine(): string {
		return self::statusLineFor($this->statusCode);
	}

	/**
	 * The status line of any code, for code that sends its own status without a Response
	 * (cf. ExceptionHandler). Sent with header(), never http_response_code() (cf. send()).
	 */
	public static function statusLineFor(int $code): string {
		$protocol = $_SERVER['SERVER_PROTOCOL'] ?? 'HTTP/1.1';
		$reason = self::REASONS[$code] ?? match (intdiv($code, 100)) {
			1 => 'Informational', 2 => 'Success', 3 => 'Redirection', 4 => 'Client Error',
			default => 'Server Error',
		};
		return "{$protocol} {$code} {$reason}";
	}

	/** Sets the view name to render. */
	public function viewName(string $viewName): self {
		$this->viewName = $viewName;
		return $this;
	}

	/**
	 * Renders the response body.
	 * Outputs JSON when the client asks for it (Accept) OR when there is no view
	 * to render (a data response built via response()) ; otherwise renders the HTML view.
	 */
	public function build(): self {
		if(Request::_wantsJson() || $this->viewName === ''){
			$this->header('content-type', 'application/json');
			$this->body = json_encode($this->data);
		}else{
			$view = new HtmlView($this->viewName,$this->data);
			$this->header('Content-Type', 'text/html; charset=UTF-8');
			$this->body = $view->render();
		}
		$this->built = true;
		return $this;
	}

	/**
	 * Sends the response to the client: status code, headers and body.
	 * Calls build() automatically for 2xx responses if not already built.
	 * Falls back to a JS redirect if headers are already sent and status is 3xx.
	 */
	public function send(): void {
		// Build le body pour les réponses 2xx et les erreurs (4xx/5xx) ;
		// pas pour les redirections 3xx qui n'ont pas de corps.
		if (!$this->built && ($this->statusCode < 300 || $this->statusCode >= 400)) {
			$this->build();
		}
		
		if (!headers_sent()) {
			// A full status line, not http_response_code(): under CGI / FastCGI (mod_fcgid)
			// PHP sends a bare `Status: 419` and Apache turns a code it doesn't know into a 500.
			header($this->statusLine(), true, $this->statusCode);
			
			foreach ($this->headers as $name => $value) {
				header("{$name}: {$value}");
			}
			
			// Si c'est une redirection, exit immédiatement
			if ($this->statusCode >= 300 && $this->statusCode < 400) {
				exit;
			}
		} else {
			// Headers déjà envoyés ET c'est une redirection = gros problème
			if ($this->statusCode >= 300 && $this->statusCode < 400) {
				// Fallback JS pour la redirection
				$location = $this->headers['Location'] ?? '/';
				echo "<script>window.location.href = '{$location}';</script>";
			}
		}
		if ($this->filePath !== null) {
			readfile($this->filePath);
			return;
		}
		echo $this->body;
	}

	/**
	 * Ends the exchange with the client, once send() is done: the session is written
	 * (its lock would keep the visitor's next request waiting), then under PHP-FPM the
	 * connection is closed. The script keeps running, but nothing it outputs reaches
	 * the client any more. Elsewhere (CLI, built-in server) only the session is closed.
	 */
	public function finish(): void {
		Session::close();
		if (function_exists('fastcgi_finish_request')) {
			fastcgi_finish_request();
		}
	}

	/** Headers set so far (name => value). */
	public function getHeaders(): array {
		return $this->headers;
	}

	/** HTTP status code of the response. */
	public function getStatus(): int {
		return $this->statusCode;
	}

	/**
	 * Content-Type header without its parameters (`text/html`), or null when not set.
	 * The header name is matched case-insensitively (build() and file() don't write it the same way).
	 */
	public function getContentType(): ?string {
		foreach ($this->headers as $name => $value) {
			if (strtolower($name) === 'content-type') {
				return strtolower(trim(explode(';', $value)[0]));
			}
		}
		return null;
	}

	/** Flashes validation errors to the session for the next request. */
	public function withErrors(array $errors): self {
		Session::set('errors', $errors);
		return $this;
	}

	/** Flashes old input data to the session so forms can be re-populated on validation failure. */
	public function withInput(array $input): self {
		Session::set('old', $input);
		return $this;
	}

	/**
	 * Adds a flash message to the session (e.g. `success`, `error`).
	 * @param string $type    flash type key (success, error, warning, info)
	 * @param string $message message to display on the next request
	 */
	public function withFlash(string $type, string $message): self {
		flash($type,$message);
		return $this;
	}

}
