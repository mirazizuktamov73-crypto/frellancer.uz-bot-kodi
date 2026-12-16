import importlib.util
from pathlib import Path
from zipfile import ZipFile

import pytest

spec = importlib.util.spec_from_file_location("runner", Path(__file__).parents[1] / "runner" / "run_job.py")
runner = importlib.util.module_from_spec(spec)
spec.loader.exec_module(runner)


def test_archive_matches_manifest(tmp_path):
    source = tmp_path / "source"
    source.mkdir()
    names = runner.materialize(source, [
        {"path": "README.md", "content": "Matn"},
        {"path": "app/index.html", "content": "<html></html>"},
    ])
    archive = tmp_path / "output.zip"
    runner.package(archive, source, names, "passed")
    with ZipFile(archive) as files:
        assert files.namelist() == ["README.md", "app/index.html", "test-log.txt"]
        assert files.read("test-log.txt") == b"passed"


@pytest.mark.parametrize("path", ["../outside","a/../../x",".github/workflows/w.yml","a\\b","readme.MD"])
def test_reject_unsafe_manifest(tmp_path, path):
    with pytest.raises(ValueError):
        runner.materialize(tmp_path, [{"path": "README.md", "content": "Info"}, {"path": path, "content": "bad"}])


def test_runner_requires_https_and_shared_key():
    env = {"NUQTA_RUNNER_URL":"http://example.org/index.php", "NUQTA_TASK":"1",
           "NUQTA_NONCE":"a"*40, "GITHUB_RUN_ID":"8", "NUQTA_RUNNER_KEY":"b"*64}
    with pytest.raises(ValueError):
        runner.Hosting(env)
    env["NUQTA_RUNNER_URL"] = "https://example.org/index.php"
    assert runner.Hosting(env).headers["X-Nuqta-Task"] == "1"
