// Uji API sungguhan: PHP + MariaDB lokal (basis data zero_test).
import { afterAll, beforeAll, describe, expect, test } from "bun:test";
import { mkdirSync, mkdtempSync, readdirSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";

const root = path.resolve(import.meta.dir, "..");
const work = mkdtempSync(path.join(tmpdir(), "zero-api-"));
const port = 8099;
const base = `http://127.0.0.1:${port}/api/`;
const PASS = "uji-lokal-12345";
const PASS2 = "uji-lokal-67890";
let server: ReturnType<typeof Bun.spawn>;

// biome-ignore lint/suspicious/noExplicitAny: bentuk respons diperiksa oleh tiap uji
type Json = any;

const client = () => {
  let cookie = "";
  const call = async (
    method: string,
    url: string,
    data?: unknown,
    headers: Record<string, string> = { "X-Zero": "1" }
  ) => {
    const form = data instanceof FormData || data instanceof Blob;
    const res = await fetch(base + url, {
      body: form ? data : data === undefined ? undefined : JSON.stringify(data),
      headers: {
        ...headers,
        ...(cookie ? { Cookie: cookie } : {}),
        ...(form || data === undefined
          ? {}
          : { "Content-Type": "application/json" }),
      },
      method,
      redirect: "manual",
    });
    const set = res.headers.get("set-cookie");
    if (set) {
      cookie = set.split(";")[0] ?? "";
    }
    const bytes = await res.arrayBuffer();
    const text = new TextDecoder().decode(bytes);
    let json: Json = null;
    try {
      json = JSON.parse(text);
    } catch {
      json = null;
    }
    return { bytes, headers: res.headers, json, status: res.status, text };
  };
  return {
    del: (u: string, d?: unknown) => call("DELETE", u, d),
    get: (u: string) => call("GET", u),
    post: (u: string, d: unknown = {}) => call("POST", u, d),
    put: (u: string, d: unknown = {}) => call("PUT", u, d),
    raw: call,
  };
};

const doc = (fields: Record<string, string>, file?: File) => {
  const f = new FormData();
  for (const [k, v] of Object.entries({ category: "decree", ...fields })) {
    f.set(k, v);
  }
  if (file) {
    f.set("file", file);
  }
  return f;
};
const pdf = (name = "sk.pdf", content = "%PDF-1.4 uji") =>
  new File([content], name, { type: "application/pdf" });

const admin = client();
const contributor = client();
const reviewer = client();
const guest = client();
let ordinary = 0;
let secret = 0;

const join = async (
  c: ReturnType<typeof client>,
  email: string,
  role: string
) => {
  const made = await admin.post("users", { email, name: role, role });
  expect(made.status).toBe(200);
  expect(
    (await c.post("login", { email, password: made.json.password })).status
  ).toBe(200);
  expect((await c.get("documents")).json.error).toBe(
    "password_change_required"
  );
  expect(
    (await c.post("password", { current: made.json.password, password: PASS2 }))
      .status
  ).toBe(200);
};

const store = () =>
  path.join(
    work,
    "storage",
    readdirSync(path.join(work, "storage")).find((f) =>
      f.startsWith("data-")
    ) ?? "tidak-ada"
  );

beforeAll(async () => {
  mkdirSync(path.join(work, "storage"));
  Bun.spawnSync(
    ["php", "-c", "dev/php.ini", "dev/init-db.php", "--fresh=zero_test"],
    { cwd: root }
  );
  server = Bun.spawn(
    ["php", "-c", "dev/php.ini", "-S", `127.0.0.1:${port}`, "router.php"],
    {
      cwd: root,
      env: {
        ...process.env,
        ZERO_CONFIG: path.join(work, "config.php"),
        ZERO_STORAGE: path.join(work, "storage"),
      },
      stderr: "ignore",
      stdout: "ignore",
    }
  );
  for (let i = 0; i < 50; i++) {
    try {
      await fetch(`${base}session`);
      return;
    } catch {
      await Bun.sleep(100);
    }
  }
});
afterAll(async () => {
  server.kill();
  await server.exited;
  rmSync(work, { force: true, recursive: true });
});

const setup = {
  dbHost: "127.0.0.1",
  dbName: "zero_test",
  dbPass: "zero-local-only",
  dbPort: "3306",
  dbUser: "zero",
  email: "Admin@Contoh.test",
  expiresOn: "2028-03-21",
  name: "Admin",
  password: PASS,
  periodName: "TS 2026/2027",
  programme: "Prodi Uji",
  submitOn: "2027-09-30",
  tsYear: "2026",
};

describe("pemasangan", () => {
  test("menolak kata sandi lemah dan basis data salah", async () => {
    expect((await guest.get("setup")).json.installed).toBe(false);
    expect(
      (await guest.post("setup", { ...setup, password: "pendek" })).json.error
    ).toBe("weak_password");
    expect(
      (await guest.post("setup", { ...setup, dbPass: "salah" })).json.error
    ).toBe("database_login_failed");
    expect(
      (await guest.post("setup", { ...setup, dbName: "tidak_ada" })).json.error
    ).toBe("database_name_failed");
    expect(
      (await guest.post("setup", { ...setup, dbPort: "3999" })).json.error
    ).toBe("database_host_failed");
    expect((await guest.get("session")).json.installed).toBe(false);
  }, 30_000);
  test("berhasil sekali lalu terkunci", async () => {
    const ok = await guest.post("setup", setup);
    expect(ok.json).toEqual({ ok: true });
    expect((await guest.post("setup", setup)).json.error).toBe(
      "already_installed"
    );
  });
});

describe("masuk dan hak akses", () => {
  test("tamu ditolak di semua data", async () => {
    for (const u of [
      "documents",
      "periods",
      "periods/1/data",
      "users",
      "settings",
      "backup",
      "activity",
      "periods/1/shares",
    ]) {
      expect((await guest.get(u)).status).toBe(401);
    }
  });
  test("permintaan tanpa header khusus ditolak", async () => {
    expect(
      (await guest.raw("POST", "login", { email: "a", password: "b" }, {})).json
        .error
    ).toBe("bad_origin");
  });
  test("admin masuk, email tidak peka huruf besar", async () => {
    expect(
      (
        await admin.post("login", {
          email: "admin@contoh.test",
          password: "salah",
        })
      ).status
    ).toBe(401);
    expect(
      (
        await admin.post("login", {
          email: "ADMIN@contoh.test",
          password: PASS,
        })
      ).json.user.role
    ).toBe("admin");
  });
  test("pengguna baru wajib mengganti kata sandi", async () => {
    await join(contributor, "kontributor@contoh.test", "contributor");
    await join(reviewer, "peninjau@contoh.test", "reviewer");
  });
  test("peran dibatasi", async () => {
    for (const c of [contributor, reviewer]) {
      expect((await c.post("users", {})).status).toBe(403);
      expect((await c.get("settings")).status).toBe(403);
      expect((await c.get("backup")).status).toBe(403);
      expect((await c.get("periods/1/shares")).status).toBe(403);
      expect((await c.get("users")).json[0].email).toBeUndefined();
    }
    expect(
      (await reviewer.post("documents", doc({ title: "x" }, pdf()))).status
    ).toBe(403);
    expect(
      (await reviewer.put("periods/1/tables/1", { content: [], version: 0 }))
        .status
    ).toBe(403);
    expect(
      (await reviewer.put("periods/1/assessments/1", { score: 2 })).status
    ).toBe(403);
  });
  test("admin terakhir tidak bisa dinonaktifkan", async () => {
    expect(
      (
        await admin.put("users/1", {
          active: false,
          email: "admin@contoh.test",
          name: "Admin",
          role: "admin",
        })
      ).json.error
    ).toBe("last_admin");
  });
  test("percobaan masuk dibatasi", async () => {
    const c = client();
    let last = 0;
    for (let i = 0; i < 9; i++) {
      last = (
        await c.post("login", { email: "korban@contoh.test", password: "x" })
      ).status;
    }
    expect(last).toBe(429);
  });
});

describe("dokumen", () => {
  test("unggah, cari, dan unduh", async () => {
    const r = await contributor.post(
      "documents",
      doc(
        {
          number: "12/UN22/2026",
          tags: "kurikulum, sk",
          title: "SK Kurikulum 100%",
          year: "2026",
        },
        pdf("SK Résumé.pdf")
      )
    );
    expect(r.status).toBe(200);
    ordinary = r.json.id;
    expect(
      (await reviewer.get("documents?q=kurikulum%202026")).json.total
    ).toBe(1);
    expect((await reviewer.get("documents?q=100%25")).json.total).toBe(1);
    expect((await reviewer.get("documents?q=1_0")).json.total).toBe(0);
    const f = await reviewer.get(`documents/${ordinary}/file`);
    expect(f.text).toBe("%PDF-1.4 uji");
    expect(f.headers.get("content-type")).toBe("application/pdf");
    expect(f.headers.get("content-disposition")).toStartWith("inline");
  });
  test("menolak jenis berkas berbahaya dan tautan bukan http", async () => {
    for (const name of [
      "shell.php",
      "x.html",
      "x.svg",
      "x.pdf.phtml",
      ".htaccess",
    ]) {
      expect(
        (await contributor.post("documents", doc({ title: "x" }, pdf(name))))
          .json.error
      ).toBe("file_type_not_allowed");
    }
    for (const url of [
      "javascript:alert(1)",
      "file:///etc/passwd",
      "bukan-url",
    ]) {
      expect(
        (await contributor.post("documents", doc({ title: "x", url }))).json
          .error
      ).toBe("invalid_url");
    }
  });
  test("berkas tersimpan tanpa ekstensi", () => {
    const files = readdirSync(path.join(store(), "files"), {
      recursive: true,
    })
      .map(String)
      .filter((f) => /[a-f0-9]{32}/u.test(f));
    expect(files.length).toBe(1);
    expect(files[0]).not.toContain(".");
  });
  test("Rahasia tidak terlihat sampai diberi izin", async () => {
    const r = await contributor.post(
      "documents",
      doc({
        confidential: "1",
        title: "Ijazah Rahasia",
        url: "https://drive.google.com/x",
      })
    );
    secret = r.json.id;
    expect((await reviewer.get("documents")).json.total).toBe(1);
    expect((await reviewer.get(`documents/${secret}`)).status).toBe(404);
    expect((await reviewer.get(`documents/${secret}/file`)).status).toBe(404);
    expect((await admin.get(`documents/${secret}`)).status).toBe(200);
    const link = await contributor.get(`documents/${secret}/file`);
    expect(link.status).toBe(302);
    const users = (await admin.get("users")).json as {
      id: number;
      role: string;
    }[];
    const rid = users.find((u) => u.role === "reviewer")?.id;
    const body = {
      category: "decree",
      confidential: true,
      title: "Ijazah Rahasia",
    };
    expect(
      (await contributor.put(`documents/${secret}`, { ...body, grants: [rid] }))
        .status
    ).toBe(200);
    expect((await reviewer.get(`documents/${secret}`)).status).toBe(200);
    await contributor.put(`documents/${secret}`, { ...body, grants: [] });
    expect((await reviewer.get(`documents/${secret}`)).status).toBe(404);
    expect(JSON.stringify((await reviewer.get("activity")).json)).not.toContain(
      "Ijazah"
    );
  });
  test("kontributor tidak bisa mengubah dokumen orang lain", async () => {
    const r = await admin.post(
      "documents",
      doc({ title: "Milik admin" }, pdf())
    );
    expect(
      (
        await contributor.put(`documents/${r.json.id}`, {
          category: "decree",
          title: "x",
        })
      ).status
    ).toBe(403);
    expect((await contributor.del(`documents/${r.json.id}`)).status).toBe(403);
    expect((await admin.del(`documents/${r.json.id}`)).json.trashed).toBe(true);
    expect((await admin.get("documents?trash=1")).json.total).toBe(1);
    expect((await admin.del(`documents/${r.json.id}`)).json.deleted).toBe(true);
  });
});

describe("bukti", () => {
  test("satu dokumen untuk banyak indikator, verifikasi oleh peninjau", async () => {
    for (const indicator of [1, 40]) {
      expect(
        (
          await contributor.post("periods/1/evidence", {
            documents: [ordinary],
            indicator,
            item: 0,
          })
        ).status
      ).toBe(200);
    }
    await contributor.post("periods/1/evidence", {
      documents: [secret],
      indicator: 45,
      item: 0,
    });
    const { evidence } = (await reviewer.get("periods/1/data")).json;
    expect(evidence).toHaveLength(3);
    const hidden = evidence.find((e: Json) => e.indicator === 45);
    expect(hidden.title).toBeNull();
    expect(hidden.documentId).toBeNull();
    const [{ id }] = evidence;
    expect(
      (await contributor.post(`evidence/${id}/verify`, { status: "approved" }))
        .status
    ).toBe(403);
    expect(
      (await reviewer.post(`evidence/${id}/verify`, { status: "rejected" }))
        .json.error
    ).toBe("required_note");
    expect(
      (await reviewer.post(`evidence/${id}/verify`, { status: "approved" }))
        .status
    ).toBe(200);
    expect(
      (
        await reviewer.post(`evidence/${hidden.id}/verify`, {
          status: "approved",
        })
      ).status
    ).toBe(404);
  });
  test("versi baru mengembalikan bukti ke antrean periksa", async () => {
    expect(
      (
        await contributor.post(
          `documents/${ordinary}/versions`,
          doc({}, pdf("v2.pdf", "%PDF v2"))
        )
      ).status
    ).toBe(200);
    const d = (await reviewer.get("periods/1/data")).json;
    expect(d.evidence.every((e: Json) => e.status === "pending")).toBe(true);
    expect(
      (await reviewer.get(`documents/${ordinary}`)).json.versions
    ).toHaveLength(2);
    expect((await reviewer.get(`documents/${ordinary}/file`)).text).toBe(
      "%PDF v2"
    );
  });
});

describe("tabel, skor, naskah", () => {
  test("suntingan bersamaan tidak saling menimpa", async () => {
    const content = [{ _k: "TS", avg: 3.5, name: "é" }];
    expect(
      (await contributor.put("periods/1/tables/1", { content, version: 0 }))
        .json.version
    ).toBe(1);
    expect(
      (await admin.put("periods/1/tables/1", { content: [], version: 0 })).json
        .error
    ).toBe("edit_conflict");
    expect(
      (await admin.put("periods/1/tables/99", { content: [], version: 0 }))
        .status
    ).toBe(422);
    expect(
      (await admin.get("periods/1/data")).json.tables["1"].content
    ).toEqual(content);
  });
  test("skor hanya 0, 1, 2", async () => {
    expect(
      (
        await contributor.put("periods/1/assessments/9", {
          reason: "alasan",
          score: 2,
        })
      ).status
    ).toBe(200);
    for (const score of [3, -1, "2", 1.5]) {
      expect(
        (await contributor.put("periods/1/assessments/9", { score })).status
      ).toBe(422);
    }
    expect(
      (await contributor.put("periods/1/assessments/74", { score: 1 })).status
    ).toBe(422);
  });
  test("instrumen: hanya Admin, diperiksa, berlaku per periode", async () => {
    const indicator = (no: number, extra = {}) => ({
      cram: "culture",
      evidence: [{ id: 7, label: ["SK", "Decree"] }],
      formula: null,
      limits: null,
      no,
      prerequisite: false,
      rubric: { 0: "", 1: "b", 2: "a", note: "", question: "q" },
      standard: 1,
      tables: ["11C"],
      title: ["Baru", "New"],
      weight: 2,
      ...extra,
    });
    const content = {
      indicators: [indicator(120)],
      limits: { five: 3, four: 2, unggul: 1 },
      name: "Uji",
      standards: { 1: ["Satu", "One"] },
    };
    const url = "periods/1/instrument";
    expect((await reviewer.get(url)).json).toMatchObject({
      content: null,
      version: 0,
    });
    expect((await contributor.put(url, { content, version: 0 })).status).toBe(
      403
    );
    expect((await guest.get(url)).status).toBe(401);
    for (const bad of [
      { ...content, indicators: [] },
      { ...content, indicators: [indicator(1), indicator(1)] },
      { ...content, indicators: [indicator(201)] },
      { ...content, indicators: [indicator(1, { standard: 2 })] },
      { ...content, indicators: [indicator(1, { weight: "2" })] },
      { ...content, indicators: [indicator(1, { tables: ["99"] })] },
      { ...content, standards: { x: ["a", "b"] } },
      "teks",
    ]) {
      expect((await admin.put(url, { content: bad, version: 0 })).json).toEqual(
        { error: "invalid_instrument" }
      );
    }
    expect((await admin.put(url, { content, version: 0 })).json.version).toBe(
      1
    );
    expect((await admin.put(url, { content, version: 0 })).status).toBe(409);
    expect((await reviewer.get(url)).json.content).toEqual(content);
    const assess = (no: number) =>
      contributor.put(`periods/1/assessments/${no}`, { score: 1 });
    expect((await assess(120)).status).toBe(200);
    expect((await assess(9)).status).toBe(422);
    expect(
      (await admin.get("periods/1/data")).json.narratives.instrument
    ).toBeUndefined();
    // Periode baru tanpa salinan mengikuti periode aktif
    const made = await admin.post("periods", { name: "Ikut", tsYear: 2030 });
    expect(
      (await admin.get(`periods/${made.json.id}/instrument`)).json.content
    ).toEqual(content);
    await admin.del(`periods/${made.json.id}`, { confirm: "Ikut" });
    expect((await admin.put(url, { content: null, version: 9 })).status).toBe(
      409
    );
    expect((await admin.put(url, { content: null, version: 1 })).status).toBe(
      200
    );
    expect((await assess(120)).status).toBe(422);
    expect((await assess(9)).status).toBe(200);
  });

  test("salin periode: naskah dan bukti ikut, status kembali menunggu", async () => {
    await contributor.put("periods/1/narratives/i1", {
      content: "Uraian",
      version: 0,
    });
    const r = await admin.post("periods", {
      copyFrom: 1,
      name: "TS 2027/2028",
      tsYear: "2027",
    });
    const d = (await admin.get(`periods/${r.json.id}/data`)).json;
    expect(d.narratives.i1.content).toBe("Uraian");
    expect(d.evidence).toHaveLength(3);
    expect(
      (await admin.del("periods/1", { confirm: "TS 2026/2027" })).json.error
    ).toBe("period_is_active");
    expect(
      (await admin.del(`periods/${r.json.id}`, { confirm: "salah" })).json.error
    ).toBe("confirm_mismatch");
  });
});

describe("tautan asesor", () => {
  test("hanya dokumen terpilih, Rahasia tertutup, bisa dicabut", async () => {
    const made = await admin.post("periods/1/shares", {
      documents: [ordinary, secret],
      expiresOn: "2099-01-01",
      label: "Asesor",
    });
    expect(made.status).toBe(200);
    const [s] = (await admin.get("periods/1/shares")).json;
    const open = (await guest.get(`share/${s.token}`)).json;
    expect(open.documents.map((d: Json) => d.id)).toEqual([ordinary]);
    expect((await guest.get(`share/${s.token}/doc/${ordinary}`)).text).toBe(
      "%PDF v2"
    );
    expect((await guest.get(`share/${s.token}/doc/${secret}`)).status).toBe(
      404
    );
    expect((await guest.get(`share/${"0".repeat(48)}`)).status).toBe(404);
    // Dokumen yang belakangan dirahasiakan langsung tertutup
    await contributor.put(`documents/${ordinary}`, {
      category: "decree",
      confidential: true,
      title: "SK",
    });
    expect((await guest.get(`share/${s.token}/doc/${ordinary}`)).status).toBe(
      404
    );
    await contributor.put(`documents/${ordinary}`, {
      category: "decree",
      title: "SK",
    });
    await admin.post(`shares/${s.id}/revoke`);
    expect((await guest.get(`share/${s.token}/doc/${ordinary}`)).status).toBe(
      404
    );
  });
  test("tanggal lampau ditolak", async () => {
    expect(
      (
        await admin.post("periods/1/shares", {
          documents: [ordinary],
          expiresOn: "2020-01-01",
          label: "x",
        })
      ).json.error
    ).toBe("invalid_expiresOn");
  });
});

describe("cadangan dan pengaturan", () => {
  test("zip berisi SQL dan berkas, tanpa sisa berkas sementara", async () => {
    const r = await admin.get("backup");
    expect(r.status).toBe(200);
    expect(r.text.startsWith("PK")).toBe(true);
    expect(r.text).toContain("database.sql");
    expect(r.text).toContain("storage/files/");
    await Bun.sleep(200);
    expect(readdirSync(store()).filter((f) => /^(sql|zip)/u.test(f))).toEqual(
      []
    );
  });
  test("rahasia Google tidak pernah dikirim balik", async () => {
    await admin.put("settings", {
      googleClientId: "id",
      googleClientSecret: "rahasia-uji",
      programme: "Prodi Uji",
    });
    const s = await admin.get("settings");
    expect(s.json.googleHasSecret).toBe(true);
    expect(s.text).not.toContain("rahasia-uji");
    expect((await guest.get("google/start")).status).toBe(404);
  });
  test("reset kata sandi memutus sesi lama", async () => {
    const users = (await admin.get("users")).json as {
      id: number;
      role: string;
    }[];
    await admin.post(
      `users/${users.find((u) => u.role === "reviewer")?.id}/reset`
    );
    expect((await reviewer.get("documents")).status).toBe(401);
  });
  test("berkas konfigurasi tidak bisa dibuka lewat web", async () => {
    for (const p of ["config.php", "../config.php", "lib.php"]) {
      expect((await guest.get(p)).text).not.toContain("zero-local-only");
    }
  });
  test("alamat satu pintu bekerja tanpa rewrite", async () => {
    const viaR = await admin.get("index.php?r=documents&size=5");
    const viaPath = await admin.get("documents?size=5");
    expect(viaR.status).toBe(200);
    expect(viaR.json).toEqual(viaPath.json);
    const r = await fetch(`http://127.0.0.1:${port}/documents`, {
      redirect: "manual",
    });
    expect(r.headers.get("location")).toBe("/#/documents");
  });
  describe("memulihkan cadangan", () => {
    const zipPath = path.join(work, "cadangan.zip");
    const special =
      "Baris 1\r\nBaris 2 'kutip' \"ganda\" \\ miring; \u{1F600} );";
    let docs: Json;
    let fileId = 0;
    /** Mengganti isi database.sql di salinan cadangan. */
    const forged = async (from: string, to: string) => {
      const target = path.join(work, "palsu.zip");
      await Bun.write(target, Bun.file(zipPath));
      const r = Bun.spawnSync(
        [
          "php",
          "-c",
          "dev/php.ini",
          "-r",
          "$z=new ZipArchive;$z->open($argv[1]);$s=$z->getFromName('database.sql');$n=preg_replace($argv[2],$argv[3],$s,1);if($n===$s)exit(1);$z->addFromString('database.sql',$n);$z->close();",
          target,
          from,
          to,
        ],
        { cwd: root }
      );
      expect(r.exitCode).toBe(0);
      return Bun.file(target).bytes();
    };
    const send = async (bytes: Uint8Array<ArrayBuffer>, size = 30_000) => {
      const { id } = (await admin.post("restore")).json;
      let offset = 0;
      while (offset < bytes.length) {
        const r = await admin.post(
          `restore/${id}/part/${offset}`,
          new Blob([bytes.slice(offset, offset + size)])
        );
        expect(r.status).toBe(200);
        offset = r.json.size;
      }
      return id as string;
    };
    test("hanya Admin yang bisa, dan potongan ganda tidak merusak berkas", async () => {
      expect((await guest.post("restore")).status).toBe(401);
      expect((await contributor.post("restore")).status).toBe(403);
      const { id } = (await admin.post("restore")).json;
      expect((await contributor.post(`restore/${id}/apply`)).status).toBe(403);
      const part = () =>
        admin.post(`restore/${id}/part/0`, new Blob(["12345"]));
      expect((await part()).json.size).toBe(5);
      expect((await part()).json.size).toBe(5);
      expect((await admin.post(`restore/${id}/check`)).json.error).toBe(
        "backup_invalid"
      );
      expect((await admin.del(`restore/${id}`)).status).toBe(200);
      expect(readdirSync(path.join(store(), "restore"))).toEqual([]);
    });
    test("cadangan yang diubah ditolak dan data lama tetap utuh", async () => {
      const made = await admin.post(
        "documents",
        doc({ description: special, title: "Dokumen ' uji" }, pdf())
      );
      expect(made.status).toBe(200);
      await Bun.write(zipPath, (await admin.get("backup")).bytes);
      docs = (await admin.get("documents")).json;
      fileId = made.json.id;
      const path32 = String.raw`/'\d{4}\/\d{2}\/[0-9a-f]{32}'/`;
      for (const [from, to] of [
        [path32, "'../../../config.php'"],
        ["/INSERT INTO `periods`/", "INSERT INTO `mysql`"],
        ["/INSERT INTO `periods` \\(`id`/", "INSERT INTO `periods` (`x`"],
        ["/SET FOREIGN_KEY_CHECKS = 1;/", ""],
        ["/^-- Cadangan Zero/", "-- Lain"],
      ] as const) {
        const id = await send(await forged(from, to));
        expect((await admin.post(`restore/${id}/check`)).json.error).toBe(
          "backup_invalid"
        );
        expect((await admin.post(`restore/${id}/apply`)).json.error).toBe(
          "backup_invalid"
        );
      }
      // Baris yang merujuk data yang tidak ada baru ketahuan di tengah pemulihan
      const id = await send(await forged("/INSERT INTO `periods` .*\n/", ""));
      expect((await admin.post(`restore/${id}/apply`)).json.error).toBe(
        "backup_invalid"
      );
      expect((await admin.get("documents")).json).toEqual(docs);
    });
    test("data, berkas, dan akun kembali seperti saat dicadangkan", async () => {
      await admin.post("documents", doc({ title: "Sesudah cadangan" }, pdf()));
      await admin.put("settings", { programme: "Prodi Lain" });
      rmSync(path.join(store(), "files"), { force: true, recursive: true });
      const id = await send(await Bun.file(zipPath).bytes());
      const check = (await admin.post(`restore/${id}/check`)).json;
      expect(check).toMatchObject({
        admins: ["admin@contoh.test"],
        missing: 0,
        programme: "Prodi Uji",
      });
      let next = 0;
      let total = 1;
      while (next < total) {
        ({ next, total } = (
          await admin.post(`restore/${id}/files/${next}`)
        ).json);
      }
      expect((await admin.post(`restore/${id}/apply`)).json).toEqual({
        ok: true,
      });
      expect((await admin.get("documents")).status).toBe(401);
      expect(readdirSync(path.join(store(), "restore"))).toEqual([]);
      await admin.post("login", { email: "admin@contoh.test", password: PASS });
      expect((await admin.get("documents")).json).toEqual(docs);
      expect((await admin.get("settings")).json.programme).toBe("Prodi Uji");
      const one = (await admin.get(`documents/${fileId}`)).json;
      expect(JSON.stringify(one)).toContain(JSON.stringify(special));
      // Tabel yang dipulihkan sama persis dengan cadangan pertama
      const again = path.join(work, "lagi.zip");
      await Bun.write(again, (await admin.get("backup")).bytes);
      const sql = (f: string) =>
        Bun.spawnSync(
          [
            "php",
            "-c",
            "dev/php.ini",
            "-r",
            "$z=new ZipArchive;$z->open($argv[1]);echo $z->getFromName('database.sql');",
            f,
          ],
          { cwd: root }
        )
          .stdout.toString()
          .split("\n")
          .filter(
            (l) =>
              l.startsWith("INSERT") &&
              !/^INSERT INTO `(activity|users)`/u.test(l)
          );
      expect(sql(again)).toEqual(sql(zipPath));
      const names = Bun.spawnSync(
        [
          "php",
          "-c",
          "dev/php.ini",
          "-r",
          "$z=new ZipArchive;$z->open($argv[1]);echo $z->numFiles;",
          again,
        ],
        { cwd: root }
      ).stdout.toString();
      expect(Number(names)).toBeGreaterThan(1);
    });
  });
  test("tidak ada galat server selama pengujian", async () => {
    const log = Bun.file(path.join(store(), "error.log"));
    expect((await log.exists()) ? await log.text() : "").toBe("");
  });
});
