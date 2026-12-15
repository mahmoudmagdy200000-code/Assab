"""Write aggregate results without copying HTTP response bodies or stack traces from JUnit."""
import json
import subprocess
import sys
from collections import Counter, defaultdict
from pathlib import Path
import xml.etree.ElementTree as ET

raw, public = map(Path, sys.argv[1:])
public.mkdir(parents=True, exist_ok=True)
definitions = json.loads(Path(__file__).with_name("purchase-r3.json").read_text())
index = defaultdict(list)
counts = Counter()
assertions = 0
safe_suite = ET.Element("testsuite", name="purchase-backend-contracts")
for path in sorted(raw.glob("*.xml")):
    for item in ET.parse(path).iter("testcase"):
        name = item.attrib["name"]
        class_name = item.attrib["class"]
        method = name.partition(" with data set ")[0]
        status = "FAIL" if any(item.find(k) is not None for k in ("error", "failure")) else (
            "SKIPPED" if item.find("skipped") is not None else "PASS"
        )
        key = class_name.replace("\\", "/").replace("Tests/", "tests/", 1) + ".php::" + method
        index[key].append(status)
        counts[status] += 1
        assertions += int(item.attrib.get("assertions", 0))
        case = ET.SubElement(safe_suite, "testcase", classname=class_name, name=name)
        if status != "PASS":
            ET.SubElement(case, "skipped" if status == "SKIPPED" else "failure")

rows = []
missing = []
for spec in definitions:
    outcomes = []
    for key in spec["backend_methods"]:
        result = index.get(key)
        if not result:
            missing.append(key)
        outcomes.extend(result or ["NOT_RUN"])
    status = next((v for v in ("FAIL", "NOT_RUN", "SKIPPED") if v in outcomes), "PASS" if outcomes else "NOT_RUN")
    rows.append({"id": spec["id"], "mapped_backend_checks": status, "journey": "NOT_RUN"})
safe_suite.attrib.update(tests=str(sum(counts.values())), failures=str(counts["FAIL"]), skipped=str(counts["SKIPPED"]))
ET.ElementTree(safe_suite).write(public / "junit.xml", encoding="utf-8", xml_declaration=True)
report = {
    "layer": "backend-contract", "environment": "isolated-sqlite-memory",
    "backend_sha": subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip(),
    "suite_counts": dict(counts), "assertions": assertions, "missing_methods": missing, "scenarios": rows,
}
(public / "purchase.json").write_text(json.dumps(report, indent=2) + "\n")
print(json.dumps({k: report[k] for k in ("backend_sha", "suite_counts", "assertions", "missing_methods")}))
sys.exit(int(bool(missing or counts["FAIL"] or counts["SKIPPED"] or not counts)))
