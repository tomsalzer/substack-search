import csv, glob, os, re, sqlite3
from bs4 import BeautifulSoup
from datetime import datetime

EXPORT_DIR = "/home/claude/substack_export"
DB_PATH = "/home/claude/randomwire_index.db"

# ── Load posts.csv for metadata ──────────────────────────────────────────────
meta = {}
with open(os.path.join(EXPORT_DIR, "posts.csv")) as f:
    for row in csv.DictReader(f):
        post_id = row["post_id"].split(".")[0]   # numeric prefix only
        meta[post_id] = row

# ── Parse HTML files ──────────────────────────────────────────────────────────
def html_to_text(path):
    with open(path, encoding="utf-8", errors="replace") as f:
        soup = BeautifulSoup(f.read(), "html.parser")
    # Remove script/style noise
    for tag in soup(["script", "style", "nav", "footer"]):
        tag.decompose()
    return soup.get_text(separator=" ", strip=True)

def slug_from_filename(fname):
    # e.g. "105312257.allstar-node-on-a-tiny-pc.html" → post_id="105312257", slug="allstar-node..."
    base = os.path.basename(fname).replace(".html", "")
    parts = base.split(".", 1)
    return parts[0], parts[1] if len(parts) > 1 else ""

# ── Build SQLite with FTS5 ────────────────────────────────────────────────────
conn = sqlite3.connect(DB_PATH)
c = conn.cursor()

c.executescript("""
DROP TABLE IF EXISTS posts_fts;
DROP TABLE IF EXISTS posts;

CREATE TABLE posts (
    post_id     TEXT PRIMARY KEY,
    slug        TEXT,
    title       TEXT,
    subtitle    TEXT,
    post_date   TEXT,
    type        TEXT,
    audience    TEXT,
    word_count  INTEGER,
    body_text   TEXT
);

CREATE VIRTUAL TABLE posts_fts USING fts5(
    post_id UNINDEXED,
    title,
    subtitle,
    body_text,
    content='posts',
    content_rowid='rowid'
);
""")

html_files = glob.glob(os.path.join(EXPORT_DIR, "posts", "*.html"))
inserted = 0
skipped = 0

for path in sorted(html_files):
    post_id, slug = slug_from_filename(path)
    
    # Skip stub files (very small — Substack sometimes emits near-empty files)
    if os.path.getsize(path) < 500:
        skipped += 1
        continue

    m = meta.get(post_id, {})
    title    = m.get("title", slug.replace("-", " ").title())
    subtitle = m.get("subtitle", "")
    post_date = m.get("post_date", "")[:10]
    ptype    = m.get("type", "newsletter")
    audience = m.get("audience", "everyone")

    body = html_to_text(path)
    word_count = len(body.split())

    c.execute("""
        INSERT OR REPLACE INTO posts
        (post_id, slug, title, subtitle, post_date, type, audience, word_count, body_text)
        VALUES (?,?,?,?,?,?,?,?,?)
    """, (post_id, slug, title, subtitle, post_date, ptype, audience, word_count, body))
    inserted += 1

# Populate FTS index
c.execute("""
    INSERT INTO posts_fts(post_id, title, subtitle, body_text)
    SELECT post_id, title, subtitle, body_text FROM posts
""")

conn.commit()
conn.close()

print(f"Done. Indexed {inserted} posts, skipped {skipped} stubs.")
print(f"Database: {DB_PATH}")
