"""Regression checks for deployment-only schema, diagnostic, and test-data tools."""
from pathlib import Path
import os
import re
import shutil
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]


class DeploymentToolHardeningTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.access = (ROOT / "admin/access_control.php").read_text(encoding="utf-8")
        cls.apache = (ROOT / ".htaccess").read_text(encoding="utf-8")
        cls.school = (ROOT / "school_config.php").read_text(encoding="utf-8")
        cls.environment = (ROOT / "env.example.php").read_text(encoding="utf-8")
        cls.config = (ROOT / "config.php").read_text(encoding="utf-8")
        cls.health = (ROOT / "admin/tools/health_check.php").read_text(encoding="utf-8")
        cls.gitignore = (ROOT / ".gitignore").read_text(encoding="utf-8")
        cls.leak_detector = (ROOT / "admin/leak_detector.php").read_text(encoding="utf-8")
        cls.seed_api = (ROOT / "admin/api_test_seed.php").read_text(encoding="utf-8")
        cls.super_dashboard = (
            ROOT / "admin/dashboards/super-admin.php"
        ).read_text(encoding="utf-8")
        cls.seed_service = (
            ROOT / "admin/backend/services/TestMemberSeed.php"
        ).read_text(encoding="utf-8")

    def test_development_and_production_secrets_are_explicitly_isolated(self):
        self.assertIn("$_envFileNames = ['.fkss_dev_env.php']", self.config)
        self.assertIn("$_envFileNames = ['.fkss_env.php', '.wbws_env.php']", self.config)
        self.assertIn("$_fkssRuntimeEnv = 'production'", self.config)
        self.assertIn("'dev', 'development' => ['.fkss_dev_env.php']", self.health)
        self.assertIn("'prod', 'production' => ['.fkss_env.php', '.wbws_env.php']", self.health)
        self.assertIn("default => []", self.health)
        self.assertIn("*_env.php", self.gitignore)
        self.assertIn(r"^\.(fkss_env|fkss_dev_env|wbws_env)\.php$", self.apache)
        for env_file in (".fkss_env.php", ".fkss_dev_env.php", ".wbws_env.php"):
            self.assertIn(env_file, self.leak_detector)
        self.assertIn("FKSS_ENV=development", self.environment)

    @unittest.skipUnless(shutil.which("php"), "php-cli is required")
    def test_runtime_env_selection_never_crosses_between_dev_and_production(self):
        # Execute the actual loader fragment in a disposable directory that
        # contains both names. No app bootstrap, database, or real credentials.
        start = self.config.index("$_fkssRuntimeEnv = '';\n")
        end = self.config.index("// Telegram bot credentials", start)
        loader = self.config[start:end]
        with tempfile.TemporaryDirectory(prefix="fkss-env-selection-") as tmp:
            root = Path(tmp)
            site = root / "site"
            site.mkdir()
            (root / ".fkss_env.php").write_text(
                "<?php define('TEST_ENV_MARKER', 'production');", encoding="utf-8"
            )
            (root / ".fkss_dev_env.php").write_text(
                "<?php define('TEST_ENV_MARKER', 'development');", encoding="utf-8"
            )
            harness = site / "env_selection.php"
            harness.write_text(
                "<?php\n" + loader +
                "echo FKSS_RUNTIME_ENV . ':' . ($_envLoaded ? TEST_ENV_MARKER : 'no-env') . ':' . FKSS_ENV_FILE_NAME;\n",
                encoding="utf-8",
            )
            for configured, expected in (
                ("development", "development:development:.fkss_dev_env.php"),
                ("production", "production:production:.fkss_env.php"),
                (None, "production:production:.fkss_env.php"),
            ):
                env = dict(os.environ)
                if configured is None:
                    env.pop("FKSS_ENV", None)
                else:
                    env["FKSS_ENV"] = configured
                proc = subprocess.run(
                    [shutil.which("php"), str(harness)],
                    capture_output=True, text=True, env=env, timeout=30,
                )
                self.assertEqual(0, proc.returncode, proc.stderr)
                self.assertEqual(expected, proc.stdout)

            # A development deployment must not silently consume the production
            # file when its own isolated secrets file is missing.
            (root / ".fkss_dev_env.php").unlink()
            env = dict(os.environ, FKSS_ENV="development")
            proc = subprocess.run(
                [shutil.which("php"), str(harness)],
                capture_output=True, text=True, env=env, timeout=30,
            )
            self.assertEqual(0, proc.returncode, proc.stderr)
            self.assertEqual("development:no-env:.fkss_dev_env.php", proc.stdout)

            env = dict(os.environ, FKSS_ENV="staging")
            proc = subprocess.run(
                [shutil.which("php"), str(harness)],
                capture_output=True, text=True, env=env, timeout=30,
            )
            self.assertIn("Setup error: FKSS_ENV must be development or production.", proc.stdout)
            self.assertNotIn("LOADED", proc.stdout)

    def test_legacy_php_migrations_are_directly_cli_only(self):
        paths = sorted((ROOT / "sql/legacy/php-migrations/admin").glob("*.php"))
        paths += sorted((ROOT / "sql/legacy/php-migrations/backend").glob("*.php"))
        self.assertTrue(paths)
        for path in paths:
            source = path.read_text(encoding="utf-8")
            guard = source.find("PHP_SAPI !== 'cli'")
            first_include = source.find("require_once")
            self.assertGreaterEqual(guard, 0, str(path.relative_to(ROOT)))
            self.assertTrue(
                first_include < 0 or guard < first_include,
                str(path.relative_to(ROOT)),
            )
            self.assertIn("versioned sql/*.sql migrations", source)

    def test_application_and_apache_deny_deployment_tools(self):
        self.assertIn("'/migrations/'", self.access)
        for tool in ("get_schema.php", "qr_diagnostic.php", "leak_detector.php"):
            self.assertIn(tool, self.access)
        for rule in (
            r"RewriteRule ^admin/migrations/",
            r"RewriteRule ^backend/migrations/",
            r"RewriteRule ^admin/get_schema\.php$",
            r"RewriteRule ^admin/id_cards/qr_diagnostic\.php$",
            r"RewriteRule (^|/)leak_detector\.php$",
        ):
            self.assertIn(rule, self.apache)

    def test_apache_denies_repository_artefacts(self):
        """Audit 2026-10-20: schema SQL, docs (incl. audit evidence), tests, scripts, tools,
        vendor, CI config and the Flutter tree are repository artefacts, never web content."""
        self.assertIn(r"RewriteRule ^(sql|docs|tests|scripts|tools|vendor|Mobile|\.github)(/|$) - [F,L]", self.apache)
        self.assertIn(r"RewriteRule \.(sql|md|sh|py|lock|ya?ml|dist)$ - [F,L]", self.apache)
        self.assertIn("database_schema\\.sql", self.apache)

    def test_diagnostics_enforce_direct_non_http_contracts(self):
        for relative in ("admin/leak_detector.php",):
            source = (ROOT / relative).read_text(encoding="utf-8")
            self.assertIn("PHP_SAPI !== 'cli'", source, relative)
        retired = (ROOT / "admin/get_schema.php").read_text(encoding="utf-8")
        self.assertIn("http_response_code(404)", retired)
        self.assertIn("versioned sql/*.sql migration", retired)
        self.assertNotIn("d:/FKSS", retired)
        self.assertNotIn("new mysqli", retired)

    def test_application_pages_do_not_link_to_web_migrations(self):
        offenders = []
        link = re.compile(r"href\s*=\s*['\"][^'\"]*migrations/", re.IGNORECASE)
        for path in ROOT.rglob("*.php"):
            relative = path.relative_to(ROOT).as_posix()
            if relative.startswith(("vendor/", "admin/vendor/")):
                continue
            if link.search(path.read_text(encoding="utf-8", errors="replace")):
                offenders.append(relative)
        self.assertEqual([], offenders)

    def test_test_data_mutation_is_explicitly_gated_and_super_admin_only(self):
        self.assertIn(
            "if (!defined('ENABLE_TEST_DATA_TOOLS')) define('ENABLE_TEST_DATA_TOOLS', false);",
            self.school,
        )
        self.assertIn("define('ENABLE_TEST_DATA_TOOLS', true);", self.environment)
        self.assertIn("ENABLE_TEST_DATA_TOOLS !== true", self.seed_api)
        self.assertIn("http_response_code(404)", self.seed_api)
        self.assertIn("$role !== 'super_admin'", self.seed_api)
        self.assertIn("session_write_close()", self.seed_api)
        self.assertIn("SecurityAuditService::record", self.seed_api)
        self.assertNotIn("$_REQUEST", self.seed_api)
        self.assertIn("'api_test_seed.php'      => ['super_admin']", self.access)
        self.assertIn("if ($testSeedEnabled)", self.super_dashboard)
        self.assertIn("if ($testSeedEnabled):", self.super_dashboard)
        self.assertIn("LOCK_EX | LOCK_NB", self.seed_service)
        self.assertIn("@rename($temporary, self::flagFile())", self.seed_service)
        self.assertNotIn("@file_put_contents(self::flagFile()", self.seed_service)


if __name__ == "__main__":
    unittest.main()
