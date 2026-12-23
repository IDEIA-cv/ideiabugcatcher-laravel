<?php

namespace IdeiaCv\BugCatcher\Console;

use IdeiaCv\BugCatcher\Client;
use IdeiaCv\BugCatcher\Support\EnvFile;
use IdeiaCv\BugCatcher\Transport\HttpTransport;
use Illuminate\Console\Command;

/**
 * Exchanges a connection PIN (IdeiaBugCatcher → project page → Gerar PIN) for this
 * installation's own project key, writes it to .env and sends a test error.
 */
class ConnectCommand extends Command
{
    protected $signature = 'ideiabugcatcher:connect
        {pin? : PIN gerado na página do projeto}
        {--endpoint= : Endereço do servidor (por omissão, IDEIABUGCATCHER_ENDPOINT)}
        {--force : Substituir a chave que já existe, sem perguntar}';

    protected $description = 'Liga este projeto ao IdeiaBugCatcher com um PIN';

    public function handle(): int
    {
        $endpoint = rtrim((string) ($this->option('endpoint') ?: config('ideiabugcatcher.endpoint')), '/');
        if (! preg_match('#^https?://[A-Za-z0-9.\-_\[\]:]+(/[A-Za-z0-9.\-_~/]*)?$#iD', $endpoint)) {
            $this->error('Endereço do servidor inválido: '.$endpoint);

            return self::FAILURE;
        }

        // The PIN goes out and the project key comes back: never in clear text, except to this machine.
        if (strtolower((string) parse_url($endpoint, PHP_URL_SCHEME)) !== 'https'
            && ! $this->isLocalHost(strtolower(trim((string) parse_url($endpoint, PHP_URL_HOST), '[]')))) {
            $this->error('Use https:// no endereço do servidor (http só é aceite para localhost): '.$endpoint);

            return self::FAILURE;
        }

        // Everything that can go wrong here is checked before the PIN is used up.
        if (config('ideiabugcatcher.api_key') && ! $this->option('force')
            && ! $this->confirm('Este projeto já tem uma chave do IdeiaBugCatcher. Substituir?', false)) {
            $this->line('Nada foi alterado. Use --force para substituir a chave.');

            return self::FAILURE;
        }

        $env = new EnvFile($this->laravel->environmentFilePath());
        $canWrite = $env->isWritable();

        $pin = trim((string) ($this->argument('pin') ?: $this->ask('PIN (gerado na página do projeto)')));
        if ($pin === '') {
            $this->error('Falta o PIN.');

            return self::FAILURE;
        }

        $this->line('A ligar a '.$endpoint.' …');
        $transport = new HttpTransport($endpoint, '', 10, 'ideiabugcatcher-laravel/'.Client::VERSION);
        [$status, $body] = $transport->post('/api/v1/connect', [
            'pin' => mb_substr($pin, 0, 32),
            'app_name' => mb_substr((string) config('app.name'), 0, 100),
            'environment' => mb_substr((string) (config('ideiabugcatcher.release_stage') ?: $this->laravel->environment()), 0, 50),
            'hostname' => mb_substr((string) gethostname(), 0, 100),
        ]);

        $key = $body['api_key'] ?? null;
        // Checked because it goes into .env: nothing but a plain key may be written there.
        if ($status !== 201 || ! is_string($key) || ! preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $key)) {
            $this->error($this->reason($status, $body, $transport->lastError));

            return self::FAILURE;
        }

        $project = $body['project']['name'] ?? null;
        $this->info('Ligado ao projeto '.(is_string($project) ? '«'.$project.'»' : 'do IdeiaBugCatcher').'.');

        $values = ['IDEIABUGCATCHER_API_KEY' => $key, 'IDEIABUGCATCHER_ENDPOINT' => $endpoint];
        if ($canWrite && $env->set($values)) {
            $this->line('Chave guardada no .env.');
        } else {
            $this->warn('Não foi possível escrever no .env. Acrescente estas linhas à configuração deste servidor (a chave não volta a ser mostrada):');
            foreach ($values as $name => $value) {
                $this->line($name.'='.$value);
            }
        }

        if ($this->laravel->configurationIsCached()) {
            $this->warn('A configuração está em cache: execute php artisan config:cache para a chave nova passar a ser usada.');
        }

        // This process still runs with the old configuration.
        config(['ideiabugcatcher.api_key' => $key, 'ideiabugcatcher.endpoint' => $endpoint]);
        $this->laravel->forgetInstance(Client::class);

        if ($this->call('ideiabugcatcher:test') !== self::SUCCESS) {
            $this->warn('A chave ficou configurada, mas o erro de teste não foi enviado. Depois de resolver, execute php artisan ideiabugcatcher:test.');
        }

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $body */
    private function reason(int $status, array $body, ?string $error): string
    {
        $message = is_string($body['message'] ?? null) ? $body['message'] : null;

        switch ($status) {
            case 0:
                return 'Servidor inacessível'.($error ? ': '.$error : '.');
            case 422:
                return ($message ?? 'PIN recusado.').' Gere outro na página do projeto.';
            case 429:
                return $message ?? 'Demasiadas tentativas. Aguarde um minuto.';
            case 404:
            case 405:
                return 'Este servidor não aceita ligação por PIN ('.$status.'). Confirme o endereço ou configure a chave à mão.';
            case 301:
            case 302:
            case 303:
            case 307:
            case 308:
                return 'O servidor redirecionou o pedido ('.$status.'). Confirme o endereço: deve ser o endereço final, com https://.';
            default:
                return 'Resposta inesperada do servidor ('.$status.').';
        }
    }

    private function isLocalHost(string $host): bool
    {
        return $host === 'localhost' || $host === '::1'
            || str_ends_with($host, '.localhost') || str_ends_with($host, '.test')
            || preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/D', $host) === 1;
    }
}
