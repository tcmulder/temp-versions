#!/usr/bin/env node
/**
 * Run WP-CLI against the WordPress Playground site created by `npm start`.
 *
 * Usage: npm run wp -- plugin list
 */
import { spawn } from "node:child_process";
import { createHash } from "node:crypto";
import { createWriteStream, existsSync, mkdirSync, statSync } from "node:fs";
import { homedir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { Readable } from "node:stream";
import { pipeline } from "node:stream/promises";
import { fileURLToPath } from "node:url";

const WP_CLI_PHAR_URL =
	"https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar";

const projectRoot = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const pluginDir = resolve(projectRoot, "plugins/example");
const cacheDir = join(projectRoot, ".cache");
const wpCliPhar = join(cacheDir, "wp-cli.phar");

function playgroundSiteDir() {
	// `start` hashes the process cwd, which npm sets to the package root.
	const siteId = createHash("sha256").update(process.cwd()).digest("hex");
	return join(homedir(), ".wordpress-playground", "sites", siteId);
}

async function ensureWpCliPhar() {
	if (existsSync(wpCliPhar) && statSync(wpCliPhar).size > 0) {
		return;
	}

	mkdirSync(cacheDir, { recursive: true });
	const response = await fetch(WP_CLI_PHAR_URL);
	if (!response.ok || !response.body) {
		throw new Error(
			`Could not download wp-cli.phar (${response.status} ${response.statusText}).`
		);
	}

	await pipeline(Readable.fromWeb(response.body), createWriteStream(wpCliPhar));
}

function runPlaygroundWpCli(siteDir, wpArgs) {
	const playgroundBin = join(
		projectRoot,
		"node_modules",
		".bin",
		"wp-playground-cli"
	);

	const args = [
		"php",
		"--php=8.3",
		"--wp=7.1",
		"--verbosity=quiet",
		"--wordpress-install-mode=install-from-existing-files-if-needed",
		"--mount-dir-before-install",
		siteDir,
		"/wordpress",
		"--mount-dir",
		pluginDir,
		"/wordpress/wp-content/plugins/example",
		"--mount-dir",
		wpCliPhar,
		"/tmp/wp-cli.phar",
		"--",
		"/tmp/wp-cli.phar",
		"--path=/wordpress",
		...wpArgs,
	];

	return new Promise((resolvePromise, reject) => {
		const child = spawn(playgroundBin, args, {
			cwd: projectRoot,
			stdio: "inherit",
		});

		child.on("error", reject);
		child.on("exit", (code, signal) => {
			if (signal) {
				reject(new Error(`WP-CLI exited from signal ${signal}.`));
				return;
			}
			resolvePromise(code ?? 1);
		});
	});
}

const siteDir = playgroundSiteDir();
if (!existsSync(join(siteDir, "wp-includes"))) {
	console.error(
		"No Playground site found. Start one with `npm start`, then retry."
	);
	process.exit(1);
}

if (!existsSync(pluginDir)) {
	console.error(`Plugin directory not found: ${pluginDir}`);
	process.exit(1);
}

try {
	await ensureWpCliPhar();
	const exitCode = await runPlaygroundWpCli(siteDir, process.argv.slice(2));
	process.exit(exitCode);
} catch (error) {
	console.error(error instanceof Error ? error.message : error);
	process.exit(1);
}
