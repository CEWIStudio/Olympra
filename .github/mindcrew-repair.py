"""MindCrew runner. Only the publisher step receives a write token."""
import json
import os
from pathlib import Path
import re
import subprocess
import sys


PROJECTS = {
    "cewisuite": (1467693835, ("apps/control/composer.lock", "apps/suite/composer.lock", "apps/suite/pnpm-lock.yaml")),
    "MindCrew": (1471831290, ("App/requirements.txt",)),
    "Heimora": (1452447320, ("Heimora.csproj",)),
    "Olympra": (1465479769, ("portal/composer.lock", "portal/resources/js/package-lock.json")),
    "CEWIStudio-Skill": (1486208361, tuple(prefix + path for prefix in ("codeskill/", ".agents/skills/codeskill/")
        for path in ("requirements-test.txt", "examples/laravel/composer.lock", "examples/go/go.mod",
                     "examples/rust/Cargo.lock", "examples/csharp/SkillChecks.csproj"))),
}
PAIRS = {"composer.lock": "composer.json", "pnpm-lock.yaml": "package.json",
         "package-lock.json": "package.json", "go.mod": "go.sum", "Cargo.lock": "Cargo.toml"}


def require(ok):
    if not ok:
        raise ValueError()


def execute(*args, cwd=None, timeout=600):
    return subprocess.run(args, cwd=cwd, check=True, timeout=timeout, stdin=subprocess.DEVNULL,
                          capture_output=True).stdout


def allowed(path):
    return {path, path.with_name(PAIRS[path.name])} if path.name in PAIRS else {path}


def regular(path):
    return path.resolve() == path.absolute() and path.is_file() and path.stat().st_size < 32_000_000


def prepare(task, paths):
    require(task["manifest"] in paths and re.fullmatch(r"[1-9]\d*", task["number"]))
    require(re.fullmatch(r"CVE-\d{4}-\d{4,}", task["cve"]))
    require(re.fullmatch(r"@?[A-Za-z0-9][A-Za-z0-9_./-]*", task["package"]) and ".." not in task["package"])
    require(re.fullmatch(r"v?\d+(?:\.\d+){1,3}", task["version"]))
    with open(os.environ["GITHUB_ENV"], "a") as out:
        print("BRANCH=mindcrew/dependabot-" + task["number"], file=out)
        print("TITLE=Fix {cve} in {package} ({version})".format(**task), file=out)


def php_image(tmp):
    dockerfile = tmp / "php"
    dockerfile.mkdir()
    (dockerfile / "Dockerfile").write_text("""FROM php:8.6-cli-trixie
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libicu-dev libzip-dev libpng-dev libpq-dev libxml2-dev && docker-php-ext-install -j2 intl zip gd pdo_pgsql bcmath pcntl soap
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
""")
    execute("docker", "build", "-q", "-t", "repair-php", str(dockerfile))
    return "repair-php"


def update(tmp, task):
    work = tmp / "checkout"
    execute("git", "clone", "--no-local", "--depth=1", Path.cwd().as_uri(), str(work))
    execute("git", "remote", "remove", "origin", cwd=work)
    path = Path(task["manifest"])
    folder = work / path.parent
    package, version = task["package"], task["version"]
    require(regular(work / path))

    def run(image, *args, offline=False):
        execute("docker", "run", "--rm", "--cap-drop=ALL", "--security-opt=no-new-privileges",
                "--network=none" if offline else "--network=bridge", "--pids-limit=512", "--memory=5g",
                "--user", f"{os.getuid()}:{os.getgid()}", "-v", f"{work}:/src", "-w", str(Path("/src") / path.parent),
                "-e", "HOME=/src/.home", "-e", "CI=true", "-e", "APP_ENV=testing",
                "-e", "DB_CONNECTION=sqlite", "-e", "DB_DATABASE=:memory:", "-e", "COREPACK_ENABLE_DOWNLOAD_PROMPT=0",
                image, *args, timeout=900)

    print("Pakket bijwerken:", path.name, flush=True)
    lock = work / path
    if path.name == "composer.lock":
        image = php_image(tmp)
        run(image, "composer", "update", package + ":" + version, "--with-dependencies", "--minimal-changes",
            "--no-plugins", "--no-scripts", "--no-interaction", "--no-progress")
        require(regular(lock))
        data = json.loads(lock.read_bytes())
        require(any(p["name"] == package and p["version"].lstrip("v") == version.lstrip("v")
                    for p in data["packages"] + data.get("packages-dev", [])))
        test = ["sh", "-ec", """if [ -f artisan ]; then
          export APP_KEY=$(php -r 'echo "base64:".base64_encode(random_bytes(32));')
          php artisan package:discover && php artisan test
        else vendor/bin/phpunit; fi"""]
    elif path.suffix == ".csproj":
        image = "mcr.microsoft.com/dotnet/sdk:10.0"
        text = lock.read_text()
        pattern = r'(<PackageReference\s+Include="' + re.escape(package) + r'"\s+Version=")[\d.]+(")'
        text, count = re.subn(pattern, lambda m: m[1]+version+m[2], text, flags=re.I)
        require(count == 1)
        lock.write_text(text)
        run(image, "dotnet", "restore", path.name, "-p:EnableWindowsTargeting=true")
        test = ["dotnet", "build", path.name, "--no-restore", "-p:EnableWindowsTargeting=true"]
    elif path.suffix == ".txt":
        image = "python:3.12-bookworm"
        text, count = re.subn("^" + re.escape(package) + r"==[\d.]+$", package+"=="+version,
                              lock.read_text(), flags=re.I | re.M)
        require(count == 1)
        lock.write_text(text)
        run(image, "python", "-m", "pip", "install", "--user", "--only-binary=:all:", "-r", path.name)
        test = ["python", "-m", "unittest", "discover"]
        if path.name == "requirements-test.txt":
            test.extend(["-s", "scripts"])
    elif path.name == "go.mod":
        image = "golang:latest"
        run(image, "go", "get", package+"@v"+version.lstrip("v"))
        test = ["go", "test", "./..."]
    elif path.name == "Cargo.lock":
        image = "rust:latest"
        run(image, "cargo", "update", "-p", package, "--precise", version)
        run(image, "cargo", "fetch", "--locked")
        test = ["cargo", "test", "--offline", "--locked"]
    else:
        image = "node:22-bookworm"
        pnpm = path.name == "pnpm-lock.yaml"
        manifest = folder / "package.json"
        require(regular(manifest))
        doc = json.loads(manifest.read_bytes())
        direct = [doc[k] for k in ("dependencies", "devDependencies") if package in doc.get(k, {})]
        if direct:
            for deps in direct:
                require(re.fullmatch(r"[~^]?[\d.]+", deps[package]))
                deps[package] = version
        else:
            config = doc.setdefault("pnpm", {}) if pnpm else doc
            overrides = config.setdefault("overrides", {})
            require(package not in overrides)
            overrides[package] = version
        manifest.write_text(json.dumps(doc, indent=2, ensure_ascii=False)+"\n")
        cli = ["corepack", "pnpm@10"] if pnpm else ["npm"]
        run(image, *cli, "install", "--ignore-scripts", *(["--no-frozen-lockfile"] if pnpm else []))
        require(regular(lock))
        if pnpm:
            require(re.search(r"^  '?"+re.escape(package+"@"+version)+r"'?:", lock.read_text(), re.M))
        else:
            require(any(k.endswith("node_modules/"+package) and v.get("version") == version
                        for k, v in json.loads(lock.read_bytes())["packages"].items()))
        test = cli + ["test" if doc["scripts"].get("test") else "run", *([] if doc["scripts"].get("test") else ["build"])]
    changes = {p: (work/p).read_bytes() for p in allowed(path) if regular(work/p)}
    require(path in changes and changes[path] != path.read_bytes())
    print("Controle:", " ".join(test[:2]), flush=True)
    run(image, *test, offline=True)
    for dest, content in changes.items():
        require(dest.resolve() == dest.absolute())
        dest.write_bytes(content)
        execute("git", "add", "--", str(dest))


def main(mode):
    owner, name = os.environ["GITHUB_REPOSITORY"].split("/")
    rid, paths = PROJECTS[name]
    require(owner == "CEWIStudio" and str(rid) == os.environ["GITHUB_REPOSITORY_ID"])
    if mode == "check":
        changed = {Path(p) for p in execute("git", "diff", "--name-only", "HEAD^1", "HEAD").decode().splitlines()}
        require(any(Path(p) in changed and changed <= allowed(Path(p)) for p in paths))
        execute("git", "diff", "--check", "HEAD^1", "HEAD")
        return
    task = json.loads(Path(os.environ["GITHUB_EVENT_PATH"]).read_bytes())["inputs"]
    if str(task.get("verify")).lower() == "true":
        require(all(regular(Path(p)) for p in paths))
        if mode == "run":
            execute("docker", "run", "--rm", "--network=none", "alpine:3.22", "true")
            print("Repository, manifesten en geïsoleerde container gecontroleerd.")
    elif mode == "prepare":
        prepare(task, paths)
    elif mode == "run":
        prepare(task, paths)
        update(Path(os.environ["RUNNER_TEMP"]), task)
    else:
        raise ValueError


if __name__ == "__main__":
    try:
        main(sys.argv[1])
    except Exception:
        sys.exit("Controle afgebroken. Er wordt geen pull request gepubliceerd.")
