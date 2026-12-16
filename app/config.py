import os
from pathlib import Path

from dotenv import load_dotenv

load_dotenv()


class Settings:
    def __init__(self):
        env = os.environ
        self.data = Path(env.get("NUQTA_DATA", "data")).resolve()
        self.admin_user = env.get("ADMIN_USER", "admin")
        self.admin_password = env.get("ADMIN_PASSWORD", "")
        self.openai_key = env.get("OPENAI_API_KEY", "")
        self.analysis_model = env.get("OPENAI_ANALYSIS_MODEL", "gpt-4o-mini")
        self.codex_model = env.get("OPENAI_CODEX_MODEL", "gpt-5.3-codex")
        self.daily_limit = int(env.get("DAILY_AI_LIMIT_MICRO_USD", "2000000"))
        self.telegram_token = env.get("TELEGRAM_BOT_TOKEN", "")
        self.telegram_users = {int(x) for x in env.get("TELEGRAM_USER_IDS", "").split(",") if x.strip()}
        self.github_token = env.get("GITHUB_TOKEN", "")
        self.github_owner = env.get("GITHUB_OWNER", "")
        self.deploy_repo = env.get("DEPLOY_WORKFLOW_REPO", "")
        self.deploy_workflow = env.get("DEPLOY_WORKFLOW_FILE", "")
        self.deploy_ref = env.get("DEPLOY_WORKFLOW_REF", "")
        self.feed_url = env.get("AUTHORIZED_JOB_FEED_URL", "")
        self.feed_token = env.get("AUTHORIZED_JOB_FEED_TOKEN", "")
        self.feed_keywords = tuple(x.strip().casefold() for x in env.get("JOB_KEYWORDS", "").split(",") if x.strip())
        self.runner = env.get("PODMAN_BIN", "podman")
        self.runner_image = env.get("RUNNER_IMAGE", "localhost/nuqta-runner:1")
        self.android_image = env.get("ANDROID_RUNNER_IMAGE", "")
        self.runner_memory = int(env.get("RUNNER_MEMORY_MB", "384"))
        self.android_memory = int(env.get("ANDROID_MEMORY_MB", "1536"))
        self.disk_floor = int(env.get("MIN_FREE_DISK_MB", "1500")) * 1024**2
        self.origin = env.get("PUBLIC_ORIGIN", "").rstrip("/")
        if self.daily_limit < 0 or min(self.runner_memory, self.android_memory, self.disk_floor) <= 0:
            raise ValueError("Invalid resource or budget setting")
