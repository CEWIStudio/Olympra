"""MindCrew runner. Only data crosses from the proposal to the isolated test job."""
import json
import os
from pathlib import Path
import re
import subprocess
import sys


def check(condition):
    if not condition:
        raise SystemExit("MindCrew validation failed")


def git(*args):
    return subprocess.check_output(["git", *args], stderr=subprocess.DEVNULL)


def validate(paths):
    errors = 0
    for path in paths:
        if not path.is_file() or path.is_symlink() or path.suffix not in {".json", ".py"}:
            continue
        try:
            if path.suffix == ".py":
                compile(path.read_bytes(), "<source>", "exec")
            else:
                json.loads(path.read_bytes())
        except (ValueError, SyntaxError, UnicodeError, RecursionError) as error:
            errors += 1
            if re.fullmatch(r"[\w./-]+", path.as_posix()):
                line = getattr(error, "lineno", 1) or 1
                print(f"::error file={path.as_posix()},line={line}::{type(error).__name__}")
    check(not errors)


def changed():
    base = "HEAD^" if int(git("rev-list","--count","--max-count=2","HEAD")) > 1 else git(
        "hash-object", "-t", "tree", "/dev/null").strip().decode()
    files = git("diff","--name-only","--diff-filter=AMRT","-z",base,"HEAD")
    validate([Path(os.fsdecode(f)) for f in files.split(b"\0") if f])


def edit():
    revision = os.environ["BASE_SHA"]
    check(git("rev-parse","HEAD").decode().strip() == revision)
    edits = json.loads(os.environ["EDITS"])
    check(isinstance(edits, list) and 1 <= len(edits) <= 5)
    paths = {}
    for item in edits:
        name, start, end, text = (item[k] for k in ("path","start","end","text"))
        path = Path(name)
        check(re.fullmatch(r"(?:[\w-]+/)*[\w.-]+\.(?:py|ts|tsx|js|jsx|mjs|cs|php|vue|go|rs|css|json|java|cpp|h)", name)
              and not re.search(r"(?i)(^|[/.\-_])(tests?|spec|fixtures?|migrations?|vendor|node_modules|auth|secrets?|credentials?|security|manifest|lock)([/.\-_]|$)", name)
              and not path.name.startswith(".") and path.resolve() == Path.cwd()/path
              and path.is_file() and path.stat().st_size <= 200000)
        check(type(start) == type(end) == int and 1 <= start <= end < start+16)
        check(isinstance(text,str) and text.strip() and len(text) <= 1500 and len(text.splitlines()) <= 20)
        paths.setdefault(path, []).append((start,end,text))
    for path, parts in paths.items():
        original = path.read_bytes()
        lines = original.decode().splitlines(keepends=True)
        limit = len(lines)+1
        for start,end,text in sorted(parts,reverse=True):
            check(end < limit)
            newline = "\r\n" if lines[end-1].endswith("\r\n") else "\n"
            lines[start-1:end] = [newline.join(text.splitlines())+newline]
            limit = start
        updated = "".join(lines).encode()
        check(updated != original)
        path.write_bytes(updated)
    validate(paths)
    return list(paths)


def tests(paths):
    # Never accept commands from the model. Select the local project's test entry points.
    def run(*cmd, cwd="."):
        print("Checking", cmd[0], flush=True)
        result = subprocess.run(cmd, cwd=cwd, stdin=subprocess.DEVNULL,
                                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        check(result.returncode == 0)

    def python(folder, suite):
        run("python3","-m","pip","install","-r",folder)
        run("python3","-B","-m","unittest","discover","-s",suite)

    if Path("App/test_multiuser.py").exists():
        python("App/requirements.txt","App")
    elif Path("codeskill/scripts/controleer.py").exists():
        python("codeskill/requirements-test.txt","codeskill/scripts")
    elif Path("Heimora.csproj").exists():
        run("dotnet","build","Heimora.csproj","-p:EnableWindowsTargeting=true")
        run("dotnet","test","Heimora.csproj","--no-build","-p:EnableWindowsTargeting=true")
    elif Path("packages/desktop-client").exists() and Path("yarn.lock").exists():
        run("corepack","enable")
        run("yarn","install","--immutable")
        for command in ("lint","typecheck","test"):
            run("yarn",command)
    else:
        projects = set()
        for path in paths:
            project = next((p for p in path.parents if any((p/f).exists() for f in
                            ("phpunit.xml","package.json","go.mod","Cargo.toml","pyproject.toml","requirements.txt"))), None)
            check(project is not None)
            projects.add(project)
        for project in projects:
            ran = False
            if (project/"phpunit.xml").exists():
                run("composer","install","--no-interaction","--prefer-dist",cwd=project)
                run("php","vendor/bin/phpunit",cwd=project)
                ran = True
            if (project/"package.json").exists() and (project/"package-lock.json").exists():
                run("npm","ci",cwd=project)
                run("npm","test",cwd=project)
                ran = True
            elif (project/"pnpm-lock.yaml").exists():
                run("corepack","pnpm","install","--frozen-lockfile",cwd=project)
                run("corepack","pnpm","test",cwd=project)
                ran = True
            elif (project/"go.mod").exists():
                run("go","test","./...",cwd=project)
                ran = True
            elif (project/"Cargo.toml").exists():
                run("cargo","test","--locked",cwd=project)
                ran = True
            elif (project/"pyproject.toml").exists() or (project/"requirements.txt").exists():
                if (project/"requirements.txt").exists():
                    run("python3","-m","pip","install","-r","requirements.txt",cwd=project)
                run("python3","-m","pip","install","pytest")
                run("python3","-m","pytest",cwd=project)
                ran = True
            check(ran)


if __name__ == "__main__":
    if sys.argv[1] == "check":
        changed()
    else:
        paths = edit()
        if sys.argv[1] == "test":
            tests(paths)
        elif sys.argv[1] == "stage":
            subprocess.run(["git","add","--",*paths],check=True)
