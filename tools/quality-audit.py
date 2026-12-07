#!/usr/bin/env python3
"""Measure PHP coverage and physical AST mutations of core or staged file adapter.

The coverage denominator is Pest's Clover statement map. Extra real process
hits may cover its existing lines, never add to or remove from that denominator.
Mutation subprocesses run isolated copies without a Composer autoloader that
could point back to unmutated sources. Invalid mutants and timeouts are not kills.
"""
import argparse
import collections
import concurrent.futures
import contextlib
import json
import os
from pathlib import Path
import re
import shutil
import signal
import subprocess
import tempfile
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get("PHP_BINARY", "php")
SUMMARY = re.compile(r"^(\d+) cases, (\d+) failures$", re.M)
CONTRACT_FAILURE = re.compile(
    r"^FAIL |RuntimeException: (?:Expected |Seed \d+ step \d+:|"
    r"Fork isolation failed|Fork during .+ failed|Unexpected parent ownership after |Uncertain cleanup was not propagated)|"
    r"Child process failed: .*?(?:indeterminate acquisition|Uncertain cleanup was not propagated|Componenta\\Lock\\LockException: Cannot acquire file lock)",
    re.M,
)


def run(work, command, env, timeout=30):
    with tempfile.TemporaryFile() as output:
        with subprocess.Popen(command, cwd=work, env=env, stdout=output,
                              stderr=subprocess.STDOUT, start_new_session=True) as process:
            try:
                code = process.wait(timeout=timeout)
            except subprocess.TimeoutExpired:
                with contextlib.suppress(ProcessLookupError):
                    os.killpg(process.pid, signal.SIGKILL)
                process.wait(timeout=5)
                code = None
        output.seek(0)
        return code, output.read().decode("utf-8", "replace")


def require_pass(work, command, env, label, timeout=90):
    code, output = run(work, command, env, timeout)
    print(output, end="", flush=True)
    if code != 0:
        raise SystemExit(f"{label} failed (exit {code})")
    return output


class Audit:
    def __init__(self, module):
        self.module = module
        self.project = ROOT if module == "core" else ROOT / "integration/file-lock"
        self.report = ROOT / ".quality" / module
        self.report.mkdir(parents=True, exist_ok=True)
        self.env = dict(os.environ, XDEBUG_MODE="off")
        self.env.pop("COMPOSER", None)
        self.env.pop("LOCK_QUALITY_COVERAGE_DIRECTORY", None)
        self.env.pop("LOCK_QUALITY_COVERAGE_SOURCE", None)
        self.env["COMPONENTA_LOCK_SRC"] = str(ROOT / "src")
        if module == "file":
            self.env["COMPOSER"] = "composer.dev.json"
            native = self.project / "vendor/componenta/file-lock/src"
            if not native.is_dir():
                raise SystemExit("Install reviewed native file-lock dependency first.")
            self.env["COMPONENTA_FILE_LOCK_SRC"] = str(native)
        self.fork_count = 8 if module == "core" else 5
        self.pest_test = "tests/LockTest.php" if module == "core" else "tests/FileLockAdapterTest.php"
        self.expected = None

    def commands(self):
        tests = [
            ("portable", [PHP, "tests/run.php", "--fail-fast"], lambda s: SUMMARY.findall(s) == [(self.expected, "0")]),
            ("fork", [PHP, "tests/fork.php"], lambda s: s.count("PASS ") == self.fork_count),
        ]
        if self.module == "core":
            tests.append(("model", [PHP, "tests/fencing-model.php"],
                          lambda s: "PASS 100000 operations, 163793 comparisons, 1218 fenced grants" in s))
        return tests

    def copy(self, work):
        shutil.copytree(self.project / "src", work / "src")
        shutil.copytree(self.project / "tests", work / "tests")

    def suite(self, work, env):
        for name, command, marker in self.commands():
            code, output = run(work, command, env, timeout=20)
            if code == 0 and marker(output):
                continue
            if code is None or "timed out" in output.lower():
                return "timeout", name, output
            if code != 0 and CONTRACT_FAILURE.search(output):
                return "killed", name, output
            return "execution-error", name, output
        return "survived", "all applicable suites", ""

    def baseline(self):
        with tempfile.TemporaryDirectory(prefix="lock-quality-control-") as directory:
            work = Path(directory)
            self.copy(work)
            code, output = run(work, [PHP, "tests/run.php"], self.env)
            match = SUMMARY.findall(output)
            if code != 0 or len(match) != 1 or match[0][1] != "0" or int(match[0][0]) == 0:
                raise SystemExit("Unmodified portable baseline failed:\n" + output)
            self.expected = match[0][0]
            status, name, output = self.suite(work, self.env)
            if status != "survived":
                raise SystemExit(f"Unmodified isolated baseline failed in {name}:\n{output}")
        print(f"Isolated {self.module} baseline passed: {self.expected} contracts and all diagnostic suites", flush=True)

    def coverage(self):
        self.baseline()
        dest = self.report / "coverage"
        if dest.exists():
            shutil.rmtree(dest)
        dest.mkdir()
        report = dest / "parent.xml"
        env = dict(self.env, XDEBUG_MODE="coverage")
        require_pass(self.project, [PHP, "vendor/bin/pest", self.pest_test, "--coverage",
                                   "--coverage-clover", str(report), "--fail-on-empty-test-suite"],
                     env, "Pest coverage")
        source = (self.project / "src").resolve()
        files = {}
        for node in ET.parse(report).iter("file"):
            path = Path(node.attrib["name"]).resolve()
            if not path.is_relative_to(source):
                raise SystemExit(f"Unexpected Clover file: {path}")
            target = files.setdefault(path.relative_to(source).as_posix(), {})
            for line in node.findall("line"):
                if line.attrib.get("type") == "stmt":
                    number = int(line.attrib["num"])
                    target[number] = target.get(number, False) or int(line.attrib["count"]) > 0
        if not files or not any(files.values()):
            raise SystemExit("Missing executable-line denominator")
        hits = dest / "hits"
        hits.mkdir()
        ini = dest / "ini"
        ini.mkdir()
        (ini / "99-lock-quality.ini").write_text(f'auto_prepend_file="{ROOT}/tools/quality-coverage-prepend.php"\n')
        env["PHP_INI_SCAN_DIR"] = env.get("PHP_INI_SCAN_DIR", "") + ":" + str(ini)
        env["LOCK_QUALITY_COVERAGE_DIRECTORY"] = str(hits)
        env["LOCK_QUALITY_COVERAGE_SOURCE"] = str(source)
        for name, command, marker in self.commands():
            output = require_pass(self.project, command, env, name)
            if not marker(output):
                raise SystemExit(f"Incomplete coverage scenario: {name}")
        reports = list(hits.glob("hits-*"))
        if not reports:
            raise SystemExit("Missing process coverage reports")
        merged = {name: {n for n, hit in lines.items() if hit} for name, lines in files.items()}
        for report in reports:
            for name, lines in json.loads(report.read_text()).items():
                path = Path(name).resolve()
                if not path.is_relative_to(source):
                    raise SystemExit(f"Unexpected source hit: {path}")
                key = path.relative_to(source).as_posix()
                if key in files:
                    merged[key].update(int(line) for line, count in lines.items() if count > 0 and int(line) in files[key])
        rows = []
        for name, lines in sorted(files.items()):
            row = dict(file=name, executable=len(lines), parent=sum(lines.values()),
                       merged=len(merged[name]), uncovered=sorted(set(lines) - merged[name]))
            rows.append(row)
            if row["executable"]:
                print(f"{name}: {row['merged']}/{row['executable']}; uncovered: {row['uncovered']}")
        total = sum(row["executable"] for row in rows)
        hit = sum(row["merged"] for row in rows)
        summary = dict(module=self.module, covered=hit, executable=total,
                       percent=100 * hit / total, processReports=len(reports))
        (dest / "merged.json").write_text(json.dumps(dict(summary=summary, files=rows), indent=2))
        print("QUALITY COVERAGE " + json.dumps(summary, sort_keys=True), flush=True)
        if 100 * hit < 90 * total:
            raise SystemExit("Merged PHP statement coverage is below 90%.")

    def records(self):
        doc = json.loads((self.project / ".mutation/generated.json").read_text())
        entries = doc["escaped"] + doc["uncovered"]
        total = doc["stats"]["totalMutantsCount"]
        if not entries or len(entries) != total or len({r["id"] for r in entries}) != total:
            raise SystemExit("Incomplete or duplicate generated mutants")
        for record in entries:
            info = record["mutator"]
            path = Path(info["originalFilePath"]).resolve().relative_to(self.project)
            if path.parts[0] != "src" or path.suffix != ".php":
                raise SystemExit(f"Unexpected mutation path: {path}")
            original = (self.project / path).read_text()
            mutated = info["mutatedSourceCode"]
            if not mutated.startswith("<?php") or original.strip() == mutated.strip():
                raise SystemExit(f"Invalid or unchanged mutation: {record['id']}")
            yield dict(id=record["id"], path=path.as_posix(), name=info["mutatorName"],
                       line=info["originalStartLine"], source=mutated, diff=record["diff"])

    def evaluate(self, record):
        result = {key: value for key, value in record.items() if key != "source"}
        with tempfile.TemporaryDirectory(prefix="lock-quality-mut-") as directory:
            work = Path(directory)
            self.copy(work)
            target = work / record["path"]
            target.write_text(record["source"], encoding="utf-8")
            code, output = run(work, [PHP, "-l", str(target)], self.env)
            if code != 0:
                return dict(result, status="invalid", suite="lint", output=output[-4000:])
            status, name, output = self.suite(work, self.env)
            return dict(result, status=status, suite=name, output=output[-4000:])

    def mutation(self):
        self.baseline()
        generated = self.project / ".mutation/generated.json"
        generated.parent.mkdir(exist_ok=True)
        generated.unlink(missing_ok=True)
        env = dict(self.env, XDEBUG_MODE="coverage")
        require_pass(self.project, [PHP, "vendor/bin/infection", "--dry-run", "--with-uncovered",
                                   "--log-verbosity=all", "--no-progress", "--threads=4"],
                     env, "AST mutation generator", timeout=180)
        mutants = list(self.records())
        dest = self.report / "mutation"
        dest.mkdir(exist_ok=True)
        shutil.copy2(generated, dest / "generated.json")
        results = []
        print(f"Evaluating {len(mutants)} {self.module} mutants", flush=True)
        with concurrent.futures.ThreadPoolExecutor(max_workers=min(4, os.cpu_count() or 1)) as pool:
            for index, result in enumerate(pool.map(self.evaluate, mutants), 1):
                results.append(result)
                if result["status"] != "killed":
                    print(f"{result['status']}: {result['path']}:{result['line']} {result['name']}\n"
                          f"{result['diff']}\n{result['output'][-500:]}", flush=True)
                if index % 25 == 0:
                    print(f"Evaluated {index}/{len(mutants)}", flush=True)
        counts = collections.Counter(r["status"] for r in results)
        summary = dict(module=self.module, total=len(results), counts=dict(counts),
                       strictScore=100 * counts["killed"] / len(results))
        (dest / "results.json").write_text(json.dumps(dict(summary=summary, results=results), indent=2))
        print("QUALITY MUTATION " + json.dumps(summary, sort_keys=True), flush=True)
        if counts["execution-error"] or counts["timeout"] or counts["invalid"]:
            raise SystemExit("Mutation diagnostics include unclassified failures, invalid mutants or timeouts.")
        if 100 * counts["killed"] < 90 * len(results):
            raise SystemExit("Strict PHP mutation score is below 90%.")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("module", choices=["core", "file"])
    parser.add_argument("mode", choices=["coverage", "mutation"])
    args = parser.parse_args()
    if os.name != "posix":
        raise SystemExit("This process audit runs on Linux/POSIX.")
    audit = Audit(args.module)
    getattr(audit, args.mode)()


if __name__ == "__main__":
    main()
