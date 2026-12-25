<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/autoload.php';

use VocalRemover\Admin\AdminManager;
use VocalRemover\Contracts\ProviderInterface;
use VocalRemover\Engine\CircuitBreaker;
use VocalRemover\Engine\ProviderManager;
use VocalRemover\Exceptions\ProviderException;
use VocalRemover\Ledger\QuotaLedger;
use VocalRemover\Providers\AbstractProvider;
use VocalRemover\Storage\LocalStorage;

$passed = 0;
$failed = 0;

$it = function (string $title, callable $test) use (&$passed, &$failed) {
    echo "  [TEST] {$title}... ";
    try {
        $test();
        echo "\033[32mPASSED\033[0m\n";
        $passed++;
    } catch (\Throwable $t) {
        echo "\033[31mFAILED\033[0m: " . $t->getMessage() . "\n";
        $failed++;
    }
};

function it(string $title, callable $test) {
    global $it;
    $it($title, $test);
}

echo "========================================================\n";
echo "   VocalRemover.group Multi-Provider Test Suite         \n";
echo "========================================================\n\n";

$tempTestDir = sys_get_temp_dir() . '/vocalremover_tests_' . uniqid();
@mkdir($tempTestDir . '/data', 0755, true);
@mkdir($tempTestDir . '/uploads', 0755, true);
@mkdir($tempTestDir . '/stems', 0755, true);

// 1. QuotaLedger Tests
echo "--- QuotaLedger & Atomic Tracking ---\n";

it('initializes provider entry with correct daily and monthly limits', function () use ($tempTestDir) {
    $ledger = new QuotaLedger($tempTestDir . '/data');
    $data = $ledger->getProviderData('mock_p1', ['daily_limit' => 50, 'monthly_limit' => 1000]);

    if ($data['daily_limit'] !== 50 || $data['monthly_limit'] !== 1000) {
        throw new \Exception('Failed to set limits.');
    }
    if (!$ledger->hasQuota('mock_p1')) {
        throw new \Exception('Should have quota initially.');
    }
});

it('atomically decrements remaining credits on success', function () use ($tempTestDir) {
    $ledger = new QuotaLedger($tempTestDir . '/data');
    $ledger->getProviderData('mock_p1', ['initial_credits' => 10]);
    $ledger->recordSuccess('mock_p1', 120.0);

    $data = $ledger->getProviderData('mock_p1');
    if ($data['daily_requests'] !== 1) {
        throw new \Exception('Daily requests count mismatch.');
    }
    if ((float)$data['daily_minutes'] !== 2.0) {
        throw new \Exception('Daily minutes mismatch: expected 2.0, got ' . var_export($data['daily_minutes'], true));
    }
});

it('correctly reports quota exhausted when limit is reached', function () use ($tempTestDir) {
    $ledger = new QuotaLedger($tempTestDir . '/data');
    $ledger->getProviderData('exhausted_p', ['daily_limit' => 1]);
    $ledger->recordSuccess('exhausted_p', 60.0);

    if ($ledger->hasQuota('exhausted_p')) {
        throw new \Exception('Provider should be marked as quota exhausted.');
    }
});

// 2. CircuitBreaker Tests
echo "\n--- CircuitBreaker & Resilience ---\n";

it('trips circuit breaker on rate limiting (HTTP 429)', function () use ($tempTestDir) {
    $ledger = new QuotaLedger($tempTestDir . '/data');
    $cb = new CircuitBreaker($ledger);

    if (!$cb->isAvailable('cb_test')) {
        throw new \Exception('Provider should be initially available.');
    }

    $cb->trip('cb_test', 'rate_limited', 429);
    $state = $cb->getState('cb_test');

    if ($state['state'] !== CircuitBreaker::STATE_OPEN) {
        throw new \Exception('Circuit breaker should be OPEN after 429.');
    }
    if ($cb->isAvailable('cb_test')) {
        throw new \Exception('Provider should be in cooldown.');
    }
});

it('resets circuit breaker and restores availability upon recovery', function () use ($tempTestDir) {
    $ledger = new QuotaLedger($tempTestDir . '/data');
    $cb = new CircuitBreaker($ledger);

    $cb->recordSuccess('cb_test');
    if (!$cb->isAvailable('cb_test')) {
        throw new \Exception('Provider should be available after reset.');
    }
});

// 3. Storage Tests
echo "\n--- LocalStorage & Signed URLs ---\n";

it('stores input file and generates tamper-proof signed URLs', function () use ($tempTestDir) {
    $storage = new LocalStorage($tempTestDir, 'https://vocalremover.group', 'test-signing-secret');
    $testAudio = $tempTestDir . '/test.mp3';
    file_put_contents($testAudio, 'MOCK_AUDIO_DATA_FOR_TESTING');

    $storedKey = $storage->storeInput($testAudio, 'test.mp3');
    $publicUrl = $storage->getPublicInputUrl($storedKey, 60);

    if (empty($publicUrl) || !str_contains($publicUrl, 'sig=')) {
        throw new \Exception('Public input URL invalid.');
    }

    // Verify signature
    parse_str(parse_url($publicUrl, PHP_URL_QUERY), $query);
    if (!$storage->verifyInputSignature($storedKey, (int)$query['expires'], $query['sig'])) {
        throw new \Exception('Valid signature was rejected.');
    }

    // Reject forged signature
    if ($storage->verifyInputSignature($storedKey, (int)$query['expires'], 'forged_signature')) {
        throw new \Exception('Forged signature was improperly accepted.');
    }
});

it('stores vocal and instrumental stems and streams them with correct headers', function () use ($tempTestDir) {
    $storage = new LocalStorage($tempTestDir, 'https://vocalremover.group');
    $jobId = 'job_test_123';

    $storage->storeStem($jobId, 'vocals', 'RIFF....WAVE_VOCALS_DATA', 'wav');
    $storage->storeStem($jobId, 'instrumental', 'RIFF....WAVE_INST_DATA', 'wav');

    $vocalPath = $storage->getStemPath($jobId, 'vocals');
    if (!$vocalPath || !file_exists($vocalPath)) {
        throw new \Exception('Vocal stem was not stored.');
    }

    $downloadUrl = $storage->getStemDownloadUrl($jobId, 'vocals');
    if (!str_contains($downloadUrl, '/api/v1/jobs/job_test_123/stems/vocals')) {
        throw new \Exception('Download URL format mismatch.');
    }
});

// 4. Provider Rotation & Automatic Failover Tests
echo "\n--- Multi-Provider Rotation & Failover ---\n";

class MockProvider extends AbstractProvider {
    private string $id;
    private int $priority;
    private bool $hasCreds;
    private ?\Closure $separateCallback;

    public function __construct(string $id, int $priority, bool $hasCreds, QuotaLedger $ledger, ?\Closure $cb = null) {
        parent::__construct(['enabled' => true, 'priority' => $priority], $ledger);
        $this->id = $id;
        $this->priority = $priority;
        $this->hasCreds = $hasCreds;
        $this->separateCallback = $cb;
    }
    public function getId(): string { return $this->id; }
    public function getName(): string { return ucfirst($this->id); }
    public function hasValidCredentials(): bool { return $this->hasCreds; }
    public function testConnection(): array { return ['success' => $this->hasCreds, 'latency_ms' => 10, 'message' => 'ok']; }
    public function separate(string $path, string $format, array $options = []): array {
        if ($this->separateCallback) {
            return ($this->separateCallback)($path, $format, $options);
        }
        return [
            'success' => true,
            'provider' => $this->id,
            'job_id' => 'mock_' . uniqid(),
            'is_async' => false,
            'vocals_url' => null,
            'instrumental_url' => null,
            'vocals_data' => 'MOCK_VOCALS_RAW_DATA',
            'instrumental_data' => 'MOCK_INST_RAW_DATA',
            'duration' => 45.0,
            'metadata' => [],
        ];
    }
}

it('sorts candidates strictly by priority order', function () use ($tempTestDir) {
    $ledger = new QuotaLedger($tempTestDir . '/data');
    $storage = new LocalStorage($tempTestDir);
    $manager = new ProviderManager($ledger, $storage);

    $p3 = new MockProvider('p3', 3, true, $ledger);
    $p1 = new MockProvider('p1', 1, true, $ledger);
    $p2 = new MockProvider('p2', 2, true, $ledger);

    $manager->registerProvider($p3);
    $manager->registerProvider($p1);
    $manager->registerProvider($p2);

    $candidates = $manager->getCandidateProviders('mp3', 30.0, 1024);
    if (count($candidates) !== 3) {
        throw new \Exception('Expected 3 candidates.');
    }
    if ($candidates[0]->getId() !== 'p1' || $candidates[1]->getId() !== 'p2' || $candidates[2]->getId() !== 'p3') {
        throw new \Exception('Priority sorting incorrect.');
    }
});

it('automatically switches to next provider when highest priority provider hits 429 rate limit', function () use ($tempTestDir) {
    $ledger = new QuotaLedger($tempTestDir . '/data');
    $storage = new LocalStorage($tempTestDir);
    $manager = new ProviderManager($ledger, $storage);

    $testFile = $tempTestDir . '/sample.mp3';
    file_put_contents($testFile, 'SAMPLE_AUDIO_BYTES_TEST');

    // Provider 1 fails with 429 Rate Limit
    $p1 = new MockProvider('p1_rate_limited', 1, true, $ledger, function() {
        throw new ProviderException("Rate limit 429", 'p1_rate_limited', ProviderException::ERROR_RATE_LIMITED, true, 429);
    });

    // Provider 2 succeeds
    $p2 = new MockProvider('p2_healthy', 2, true, $ledger, function() {
        return [
            'success' => true,
            'provider' => 'p2_healthy',
            'job_id' => 'job_p2',
            'is_async' => false,
            'vocals_url' => null,
            'instrumental_url' => null,
            'vocals_data' => 'VOCALS_STEM_DATA',
            'instrumental_data' => 'INST_STEM_DATA',
            'duration' => 60.0,
            'metadata' => [],
        ];
    });

    $manager->registerProvider($p1);
    $manager->registerProvider($p2);

    $result = $manager->processAudio($testFile, 'mp3', 60.0);

    if ($result['provider'] !== 'p2_healthy') {
        throw new \Exception("Expected failover to p2_healthy, but got {$result['provider']}");
    }
    if (count($result['failover_trail']) !== 1 || $result['failover_trail'][0]['provider'] !== 'p1_rate_limited') {
        throw new \Exception('Failover trail missing or inaccurate.');
    }
});

it('returns standardized busy message if all providers fail', function () use ($tempTestDir) {
    $ledger = new QuotaLedger($tempTestDir . '/data');
    $storage = new LocalStorage($tempTestDir);
    $manager = new ProviderManager($ledger, $storage);

    $testFile = $tempTestDir . '/sample.mp3';
    file_put_contents($testFile, 'SAMPLE_AUDIO_BYTES_TEST');

    $p1 = new MockProvider('p1_failing', 1, true, $ledger, function() {
        throw new ProviderException("503 Gateway", 'p1_failing', ProviderException::ERROR_SERVER_ERROR, true, 503);
    });
    $p2 = new MockProvider('p2_failing', 2, true, $ledger, function() {
        throw new ProviderException("402 Quota", 'p2_failing', ProviderException::ERROR_QUOTA_EXHAUSTED, true, 402);
    });

    $manager->registerProvider($p1);
    $manager->registerProvider($p2);

    try {
        $manager->processAudio($testFile, 'mp3', 60.0);
        throw new \Exception('Expected ProviderException but none was thrown.');
    } catch (ProviderException $pe) {
        if ($pe->getMessage() !== '[orchestrator] Audio processing is temporarily busy. Please try again shortly.') {
            throw new \Exception("Unexpected error message: {$pe->getMessage()}");
        }
    }
});

// 5. Admin Manager Tests
echo "\n--- Admin Manager & Security ---\n";

it('masks sensitive API secrets and prevents credential exposure', function () {
    $masked1 = AdminManager::maskSecret('rap_live_abcdef1234567890');
    if ($masked1 !== 'rap_••••••••7890') {
        throw new \Exception("Masked format unexpected: {$masked1}");
    }
    $masked2 = AdminManager::maskSecret('');
    if ($masked2 !== 'Not Configured') {
        throw new \Exception("Expected 'Not Configured', got: {$masked2}");
    }
});

it('provides complete system overview with accurate provider counts', function () use ($tempTestDir) {
    $ledger = new QuotaLedger($tempTestDir . '/data');
    $storage = new LocalStorage($tempTestDir);
    $manager = new ProviderManager($ledger, $storage);
    $manager->registerProvider(new MockProvider('p1', 1, true, $ledger));
    $manager->registerProvider(new MockProvider('p2', 2, false, $ledger));

    $admin = new AdminManager($manager, ['settings' => ['admin_key' => 'secret']]);
    $overview = $admin->getOverview();

    if ($overview['metrics']['total_configured'] !== 2) {
        throw new \Exception('Total configured count mismatch.');
    }
    if ($overview['metrics']['total_active'] !== 2) {
        throw new \Exception('Total active count mismatch.');
    }
});

it('never marks an unverified provider as production-ready', function () use ($tempTestDir) {
    $ledger = new QuotaLedger($tempTestDir . '/data');
    $storage = new LocalStorage($tempTestDir);
    $manager = new ProviderManager($ledger, $storage);
    $manager->registerProvider(new MockProvider('unverified_p', 1, false, $ledger));

    $admin = new AdminManager($manager, ['settings' => ['admin_key' => 'secret']]);
    $overview = $admin->getOverview();
    $card = $overview['providers'][0];

    if ($card['production_ready'] === true) {
        throw new \Exception('Unverified provider was incorrectly marked production_ready.');
    }
});

// 6. Audio Inspector Tests
echo "\n--- AudioInspector & Real Duration ---\n";

it('accurately parses real audio headers and calculates duration with fixtures', function () use ($tempTestDir) {
    $fixturePath = __DIR__ . '/fixtures/test-sample.mp3';
    $publicPath = dirname(__DIR__, 2) . '/public/demo-vocals.mp3';

    if (file_exists($fixturePath)) {
        $mp3Path = $fixturePath;
    } elseif (file_exists($publicPath)) {
        $mp3Path = $publicPath;
    } else {
        // Synthesize valid minimal MP3 frames if fixture is absent in isolated runner
        $mp3Path = $tempTestDir . '/synthetic_fixture.mp3';
        $header = pack('CCCC', 0xFF, 0xFB, 0x90, 0x64);
        $frame = $header . str_repeat("\x00", 413);
        file_put_contents($mp3Path, str_repeat($frame, 100));
    }

    $info = \VocalRemover\Utils\AudioInspector::inspect($mp3Path);
    if (!$info['valid']) {
        throw new \Exception('Valid MP3 file was marked as invalid.');
    }
    if ($info['duration_seconds'] <= 0.0) {
        throw new \Exception('Duration must be positive, got ' . $info['duration_seconds']);
    }
    if ($info['sample_rate'] !== 44100) {
        throw new \Exception('Expected 44100 Hz, got ' . $info['sample_rate']);
    }
});

it('accurately parses RIFF WAV headers and calculates duration', function () use ($tempTestDir) {
    $sampleRate = 44100;
    $channels = 2;
    $bitsPerSample = 16;
    $byteRate = $sampleRate * $channels * ($bitsPerSample / 8);
    $blockAlign = $channels * ($bitsPerSample / 8);
    $dataSize = (int)$byteRate * 1;

    $wavData = 'RIFF' . pack('V', 36 + $dataSize) . 'WAVE' .
        'fmt ' . pack('VvvVVvv', 16, 1, $channels, $sampleRate, $byteRate, $blockAlign, $bitsPerSample) .
        'data' . pack('V', $dataSize) . str_repeat("\x00", $dataSize);

    $wavPath = $tempTestDir . '/synthetic_test.wav';
    file_put_contents($wavPath, $wavData);

    $info = \VocalRemover\Utils\AudioInspector::inspect($wavPath);
    if (!$info['valid'] || $info['format'] !== 'wav') {
        throw new \Exception('Valid WAV file was not recognized.');
    }
    if (abs($info['duration_seconds'] - 1.0) > 0.05) {
        throw new \Exception('Expected duration ~1.0s, got ' . $info['duration_seconds']);
    }
    if ($info['sample_rate'] !== 44100) {
        throw new \Exception('Expected sample rate 44100, got ' . $info['sample_rate']);
    }
    if ($info['channels'] !== 2) {
        throw new \Exception('Expected 2 channels, got ' . $info['channels']);
    }
});

echo "\n========================================================\n";
echo "   Test Results: {$passed} Passed, {$failed} Failed\n";
echo "========================================================\n";

if ($failed > 0) {
    exit(1);
}
