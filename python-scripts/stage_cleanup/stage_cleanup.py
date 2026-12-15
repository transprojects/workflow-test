"""Old stage-folder cleanup for REV, PMC, FIN and ISSCOR articles (used by stage_cleanup.php).

Keeps the article's current stage and the stage folder just before it, deletes the older ones.
If the current stage folder is not on disk, the latest two stage folders that exist are kept instead:
    current FIN1, folders FP REV1 REV2 REV3 REV4 FIN1  ->  delete FP REV1 REV2 REV3, keep REV4 FIN1
    current FIN2, folders FP REV1 FIN1 FIN2            ->  delete FP REV1,           keep FIN1 FIN2
    current REV3, folders FP REV1 REV2 REV3            ->  delete FP REV1,           keep REV2 REV3
    current ISSCOR1, folders FP REV1 FIN1 ISSCOR1     ->  delete FP REV1,           keep FIN1 ISSCOR1
Stage order: FP < REV<n> < PMC<n> < FIN<n> < ISSCOR<n> < ISSFIN<n>.
Only folders named FP, REV<n>, PMC<n>, FIN<n> or ISSCOR<n> (never a later ISSFIN<n>) directly inside the article folder are ever touched.

Input  (stdin, JSON):  {"mode": "dryrun" | "delete",
                        "articles": [{"id": 1, "pub_id": "X", "stage": "FIN1", "bases": ["<article folder>", ...],
                                      "approved": ["<folder path>", ...]   # delete mode: the dry-run list
                                     }]}
Output (stdout, JSON): {"ok": true, "articles": [{"id": 1, "status": "ready|nothing|skipped|done|partial|changed",
                                                  "message": "...", "folders": [...]}]}
Standard library only.
"""
import json
import os
import re
import shutil
import stat
import sys

# Nothing outside these folders can be deleted. Add the server's other production roots here.
ALLOWED_ROOTS = [
    "E:/New_Workflow_Files/JOURNAL/production",
    "E:/New_Workflow_Files/JOURNAL/downloads",
    "J:/JOURNAL/production",
    "J:/JOURNAL/downloads",
]

# Folders that may be measured (read only, mode "size"). Deleting is still limited to ALLOWED_ROOTS.
SIZE_ROOTS = ["E:/New_Workflow_Files", "J:/JOURNAL"]

STAGE_RE = re.compile(r"^(FP|REV(\d+)|PMC(\d+)|FIN(\d+)|ISSCOR(\d+)|ISSFIN(\d+))$", re.IGNORECASE)


def rank(name):
    """Position of a stage folder in the life of an article: FP < REV1.. < PMC1.. < FIN1.. < ISSCOR1.. < ISSFIN1.."""
    m = STAGE_RE.match(name or "")
    if not m:
        return None
    if m.group(2) is not None:
        return (1, int(m.group(2)))
    if m.group(3) is not None:
        return (2, int(m.group(3)))
    if m.group(4) is not None:
        return (3, int(m.group(4)))
    if m.group(5) is not None:
        return (4, int(m.group(5)))
    if m.group(6) is not None:
        return (5, int(m.group(6)))
    return (0, 0)


def norm(path):
    return os.path.normcase(os.path.realpath(path))


def is_inside(path, root):
    p, r = norm(path), norm(root)
    return p.startswith(r.rstrip("\\/") + os.sep)


def is_link(path):
    """Symlink or Windows junction: never follow or delete these."""
    if os.path.islink(path):
        return True
    attrs = getattr(os.lstat(path), "st_file_attributes", 0)
    return bool(attrs & getattr(stat, "FILE_ATTRIBUTE_REPARSE_POINT", 0x400))


def measure(path):
    files, size = 0, 0
    for root, _dirs, names in os.walk(path):
        for n in names:
            files += 1
            try:
                size += os.path.getsize(os.path.join(root, n))
            except OSError:
                pass
    return files, size


def safe_article_dir(base, pub_id):
    base = os.path.normpath(base)
    if os.path.basename(base).lower() != pub_id.lower():
        return False
    return any(is_inside(base, r) for r in ALLOWED_ROOTS)


def folder_size(path):
    """(files, bytes) under path; linked folders are not followed."""
    files, size, todo = 0, 0, [path]
    while todo:
        try:
            with os.scandir(todo.pop()) as entries:
                for e in entries:
                    try:
                        st = e.stat(follow_symlinks=False)
                        if e.is_symlink() or getattr(st, "st_file_attributes", 0) & 0x400 and e.is_dir():
                            continue
                        if e.is_dir(follow_symlinks=False):
                            todo.append(e.path)
                        else:
                            files += 1
                            size += st.st_size
                    except OSError:
                        pass
        except OSError:
            pass
    return files, size


def measure_dirs(dirs):
    """dirs: [{"key": "p", "path": "..."}] -> {"p": {"files": n, "size": n}} (summed per key)."""
    out = {}
    for d in dirs:
        path = os.path.normpath(str(d.get("path") or ""))
        if not os.path.isdir(path) or not any(is_inside(path, r) for r in SIZE_ROOTS):
            continue
        files, size = folder_size(path)
        t = out.setdefault(str(d.get("key")), {"files": 0, "size": 0})
        t["files"] += files
        t["size"] += size
    return out


def plan_article(art):
    """Scan the article folder(s) and decide what is kept and what is deleted. Deletes nothing."""
    res = {"id": art.get("id"), "status": "skipped", "message": "", "folders": []}
    pub_id = str(art.get("pub_id") or "").strip()
    stage = str(art.get("stage") or "").strip().upper()

    if not pub_id or pub_id in (".", "..") or re.search(r'[\\/:*?"<>|]', pub_id):
        res["message"] = "Article ID cannot be used as a folder name."
        return res
    if not re.match(r"^(REV|PMC|FIN|ISSCOR)\d+$", stage):
        res["message"] = "Current stage is %s; only REV, PMC, FIN and ISSCOR stages are cleaned." % (stage or "empty")
        return res

    bases = [b for b in art.get("bases", []) if os.path.isdir(b)]
    if not bases:
        res["message"] = "Article folder not found on the server."
        return res

    notes = []
    for base in bases:
        if not safe_article_dir(base, pub_id):
            notes.append("Ignored (outside the allowed folders): %s" % base)
            continue
        found = {}
        for name in os.listdir(base):
            full = os.path.join(base, name)
            if rank(name) is not None and os.path.isdir(full):
                found[name] = full
        if any(rank(n) > rank(stage) for n in found):
            res["folders"] = []
            res["message"] = "A later stage folder than %s exists; check the article stage first." % stage
            return res
        older = sorted((n for n in found if rank(n) < rank(stage)), key=rank)
        if any(n.upper() == stage for n in found):
            keep_names = {n for n in found if n.upper() == stage} | set(older[-1:])     # current stage + the one before it
        else:
            # current stage folder not on disk (files may have moved on): keep the latest two that exist
            keep_names = set(older[-2:])
            if older:
                notes.append("%s folder not found, keeping the latest two (%s)." % (stage, ", ".join(n.upper() for n in sorted(keep_names, key=rank))))
        for name in sorted(found, key=rank):
            path = found[name].replace("\\", "/")
            keep = name in keep_names
            linked = is_link(found[name])
            files, size = (0, 0) if linked else measure(found[name])
            res["folders"].append({
                "stage": name.upper(), "path": path, "files": files, "size": size,
                "action": "keep" if keep or linked else "delete",
                "note": "linked folder, left alone" if linked else "",
            })

    if not res["folders"]:
        notes.append("No stage folders found, so nothing will be deleted.")
        res["message"] = " ".join(notes)
        return res                                      # stays "skipped"
    res["status"] = "ready" if any(f["action"] == "delete" for f in res["folders"]) else "nothing"
    if res["status"] == "nothing":
        notes.append("Nothing older to delete.")
    res["message"] = " ".join(notes)
    return res


def _make_writable(func, path, _exc):
    os.chmod(path, stat.S_IWRITE)
    func(path)


def delete_article(art):
    res = plan_article(art)
    if res["status"] != "ready":
        return res
    approved = {os.path.normcase(os.path.normpath(p)) for p in art.get("approved", [])}
    wanted = [f for f in res["folders"] if f["action"] == "delete"]
    if {os.path.normcase(os.path.normpath(f["path"])) for f in wanted} != approved:
        res["status"] = "changed"
        res["message"] = "Folders changed since the dry run. Run the dry run again."
        return res

    failed = 0
    for f in wanted:
        try:
            shutil.rmtree(f["path"], onerror=_make_writable)
            f["result"] = "deleted"
        except OSError as ex:
            failed += 1
            f["result"] = "failed"
            f["note"] = str(ex)[:200]
    res["status"] = "partial" if failed else "done"
    if failed:
        res["message"] = "%d folder(s) could not be deleted (a file may be open)." % failed
    return res


def main():
    try:
        req = json.loads(sys.stdin.buffer.read().decode("utf-8"))
        if req.get("mode") == "size":
            print(json.dumps({"ok": True, "sizes": measure_dirs(req.get("dirs", []))}))
            return
        run = {"dryrun": plan_article, "delete": delete_article}[req["mode"]]
    except (ValueError, KeyError) as ex:
        print(json.dumps({"ok": False, "error": "Bad request: %s" % ex}))
        return
    out = []
    for art in req.get("articles", []):
        try:
            out.append(run(art))
        except Exception as ex:  # one bad article must not stop the rest
            out.append({"id": art.get("id"), "status": "skipped", "message": str(ex)[:200], "folders": []})
    print(json.dumps({"ok": True, "articles": out}))


if __name__ == "__main__":
    main()
