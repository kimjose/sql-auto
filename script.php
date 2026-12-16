<?php
function runMysqlQuery(string $configFile, string $ip, string $database, string $sql): array
{
    $command = [
        'mysql',
        "--defaults-file=$configFile",
        '--batch',
        '--raw',
        "--host=$ip",
        "--database=$database",
    ];
    $descriptorSpec = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open($command, $descriptorSpec, $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start the mysql client.');
    }

    fwrite($pipes[0], $sql);
    fclose($pipes[0]);

    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);

    return [
        'exit_code' => proc_close($process),
        'stdout' => $stdout === false ? '' : $stdout,
        'stderr' => $stderr === false ? '' : $stderr,
    ];
}

try {
    // Check command line arguments
    if ($argc < 4) {
        echo "Usage: php script.php <file_path> <database_name> <output_dir> [ip_address]\n";
        echo "  file_path: Path to SQL file\n";
        echo "  database_name: Name of the database to connect to\n";
        echo "  output_dir: Required directory where CSV files will be saved\n";
        echo "  ip_address: (Optional) Specific IP address to run query for. If not provided, runs for all sites.\n";
        exit(1);
    }

    $outputDir = trim($argv[3]);
    if ($outputDir === '') {
        throw new InvalidArgumentException('Output directory cannot be empty.');
    }
    $outputDir = rtrim($outputDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    if (!is_dir($outputDir) && !mkdir($outputDir, 0777, true) && !is_dir($outputDir)) {
        throw new RuntimeException("Unable to create output directory: $outputDir");
    }
    if (!is_writable($outputDir)) {
        throw new RuntimeException("Output directory is not writable: $outputDir");
    }

    // Get the file path from the command line arguments
    $file_path = $argv[1];
    
    // Get the database name from the command line arguments
    $database_name = $argv[2];

    // Get optional IP address parameter
    $target_ip = isset($argv[4]) ? $argv[4] : null;

    // Check if the file exists
    if (!file_exists($file_path)) {
        echo "File not found: $file_path\n";
        exit(1);
    }

    // Read the contents of the file
    $file_contents = file_get_contents($file_path);
    if ($file_contents === false) {
        throw new RuntimeException("Unable to read SQL file: $file_path");
    }

    // Display the contents of the file
    echo "Contents of $file_path:\n";
    echo $file_contents;
    echo "\n" . str_repeat("=", 50) . "\n";

    // Read sites.json
    $sites_file = __DIR__ . '/sites.json';
    if (!file_exists($sites_file)) {
        echo "Error: sites.json file not found at $sites_file\n";
        exit(1);
    }

    $data = file_get_contents($sites_file);
    if ($data === false) {
        throw new RuntimeException("Unable to read sites.json at $sites_file");
    }
    $sites = json_decode($data, true);

    if (!is_array($sites)) {
        throw new RuntimeException('Error: Failed to parse sites.json: ' . json_last_error_msg());
    }

    $configFile = __DIR__ . '/.my.cnf';
    if (!is_file($configFile) || !is_readable($configFile)) {
        throw new RuntimeException("MySQL config file not found or not readable: $configFile");
    }

    // If IP address is provided, find the specific site
    if ($target_ip !== null) {
        $found_site = null;
        foreach ($sites as $site) {
            if ($site['ip'] === $target_ip) {
                $found_site = $site;
                break;
            }
        }

        if ($found_site === null) {
            echo "\033[31mError:\033[0m IP address '$target_ip' not found in sites.json\n";
            echo "Available IPs:\n";
            foreach ($sites as $site) {
                echo "  - {$site['ip']} ({$site['name']})\n";
            }
            exit(1);
        }

        // Run query for specific site
        $ip = $found_site['ip'];
        $name = $found_site['name'];
        $file = $outputDir . $name;

        echo "\033[94mRunning query for specific site:\033[0m\n";
        echo "  Site: $name\n";
        echo "  IP: $ip\n";
        echo "  Output file: $file.csv\n";
        echo str_repeat("-", 50) . "\n";

        echo "\033[93mRunning query for $name ................: \033[0m\n";
        $result = runMysqlQuery($configFile, $ip, $database_name, $file_contents);
        $error_output = trim($result['stderr']);

        if ($result['exit_code'] !== 0) {
            echo "\033[31mError:\033[0m Query failed for $name.\n";
            echo 'Error output: ' . ($error_output !== '' ? $error_output : trim($result['stdout'])) . "\n";
            exit(1);
        } else {
            echo "\033[32mSuccess:\033[0m Query executed successfully for $name.\n";
            // Convert tabs to commas and save to CSV file
            $csv_content = str_replace("\t", ",", $result['stdout']);
            $bytes_written = file_put_contents("$file.csv", $csv_content);
            if ($bytes_written === false) {
                throw new RuntimeException("Unable to write output file: $file.csv");
            }
            echo "Output saved to: $file.csv (Size: $bytes_written bytes)\n";
        }
    } else {
        // Run for all sites (original behavior)
        echo "\033[94mRunning query for all sites:\033[0m\n";
        echo str_repeat("-", 50) . "\n";

        $success_count = 0;
        $failed_count = 0;

        foreach ($sites as $site) {
            $ip = $site['ip'];
            $name = $site['name'];
            $file = $outputDir . $name;
            echo "\033[93mRunning query for $name ................: \033[0m";
            $result = runMysqlQuery($configFile, $ip, $database_name, $file_contents);
            $error_output = trim($result['stderr']);

            if ($result['exit_code'] !== 0) {
                echo "\033[31mFailed\033[0m\n";
                echo 'Error output: ' . ($error_output !== '' ? $error_output : trim($result['stdout'])) . "\n";
                $failed_count++;
            } else {
                echo "\033[32mSuccess\033[0m\n";
                // Convert tabs to commas and save to CSV file
                $csv_content = str_replace("\t", ",", $result['stdout']);
                $bytes_written = file_put_contents("$file.csv", $csv_content);
                if ($bytes_written === false) {
                    throw new RuntimeException("Unable to write output file: $file.csv");
                }
                $success_count++;
            }
        }

        $total_sites = sizeof($sites);
        echo "\n" . str_repeat("=", 50) . "\n";
        echo "\033[32mSummary:\033[0m\n";
        echo "  Total sites: $total_sites\n";
        echo "  Successful: $success_count\n";
        echo "  Failed: $failed_count\n";

        if ($failed_count > 0) {
            exit(1);
        }
    }
} catch (Throwable $th) {
    echo " \033[31m Error: \033[91m" . $th->getMessage() . "\033[0m\n";
    exit(1);
}
