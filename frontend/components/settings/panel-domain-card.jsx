"use client";

import { useEffect, useState } from "react";
import { toast } from "sonner";
import { Globe, Loader2, Lock, ShieldCheck } from "lucide-react";
import { api } from "@/lib/api/client";
import { apiMessage } from "@/lib/api/error-message";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";

const SSL_MODES = [
  {
    id: "letsencrypt",
    title: "Let's Encrypt (Auto SSL)",
    desc: "Issue and auto-renew free HTTPS certificate via Certbot.",
  },
  {
    id: "custom",
    title: "Custom SSL / Cloudflare",
    desc: "Paste your Cloudflare Origin Certificate or paid SSL cert & key.",
  },
  {
    id: "proxy",
    title: "External Proxy / Tunnel",
    desc: "Terminate SSL at Cloudflare Tunnel, Caddy, or a load balancer.",
  },
];

export function PanelDomainCard({ canManage = false }) {
  const [status, setStatus] = useState(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [form, setForm] = useState({
    panel_domain: "",
    api_domain: "",
    ssl_mode: "letsencrypt",
    certificate_pem: "",
    private_key_pem: "",
    ca_bundle_pem: "",
  });

  useEffect(() => {
    let cancelled = false;
    api
      .get("/panel/domain")
      .then((res) => {
        if (cancelled) return;
        const info = res.data?.panel_domain ?? null;
        setStatus(info);
        if (info) {
          setForm((prev) => ({
            ...prev,
            panel_domain: info.panel_domain || "",
            api_domain: info.api_domain || "",
          }));
        }
      })
      .catch(() => {})
      .finally(() => {
        if (!cancelled) setLoading(false);
      });
    return () => {
      cancelled = true;
    };
  }, []);

  async function handleSubmit(e) {
    e.preventDefault();
    setSaving(true);
    try {
      const res = await api.post("/panel/domain", form);
      setStatus(res.data?.panel_domain ?? status);
      toast.success(res.data?.message || "Panel domain updated.");
    } catch (err) {
      toast.error(apiMessage(err, "Failed to update panel domain."));
    } finally {
      setSaving(false);
    }
  }

  return (
    <Card>
      <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-3">
        <div className="flex items-start gap-3">
          <span className="flex size-9 shrink-0 items-center justify-center rounded-lg border border-primary/25 bg-primary/10 text-primary">
            <Globe className="size-4" />
          </span>
          <div>
            <CardTitle className="text-base">Custom Panel Domain &amp; HTTPS</CardTitle>
            <CardDescription>
              Configure your own panel and API domains with automatic Let&apos;s Encrypt, Cloudflare Origin SSL, or external proxy mode.
            </CardDescription>
          </div>
        </div>
        {status ? (
          <div className="flex flex-wrap items-center gap-2">
            <Badge variant="outline" className="font-mono text-xs font-normal uppercase">
              {status.web_server}
            </Badge>
            <Badge variant={status.ssl_enabled ? "success" : "warning"} className="gap-1 font-normal">
              {status.ssl_enabled ? <ShieldCheck className="size-3.5" /> : <Lock className="size-3.5" />}
              {status.ssl_enabled ? "HTTPS" : "HTTP"}
            </Badge>
          </div>
        ) : null}
      </CardHeader>

      <CardContent className="space-y-4">
        {loading ? (
          <div className="flex items-center gap-2 py-4 text-sm text-muted-foreground">
            <Loader2 className="size-4 animate-spin" />
            Loading panel domain status...
          </div>
        ) : (
          <form onSubmit={handleSubmit} className="min-w-0 space-y-5">
            {status?.server_ip ? (
              <div className="rounded-lg border bg-muted/40 px-4 py-3 text-xs text-muted-foreground">
                Point DNS <strong className="text-foreground">A records</strong> for both domains to{" "}
                <code className="rounded border bg-card px-1.5 py-0.5 font-mono text-foreground">
                  {status.server_ip}
                </code>{" "}
                before issuing Let&apos;s Encrypt SSL.
              </div>
            ) : null}

            <div className="grid gap-4 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label htmlFor="panel-domain-ui">Panel Domain</Label>
                <Input
                  id="panel-domain-ui"
                  value={form.panel_domain}
                  onChange={(e) => setForm((f) => ({ ...f, panel_domain: e.target.value }))}
                  placeholder="panel.example.com"
                  disabled={!canManage || saving}
                  required
                />
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="panel-domain-api">API Domain</Label>
                <Input
                  id="panel-domain-api"
                  value={form.api_domain}
                  onChange={(e) => setForm((f) => ({ ...f, api_domain: e.target.value }))}
                  placeholder="api.example.com"
                  disabled={!canManage || saving}
                  required
                />
              </div>
            </div>

            <div className="space-y-2">
              <Label>SSL Mode</Label>
              <div className="grid gap-2.5 sm:grid-cols-3">
                {SSL_MODES.map((mode) => {
                  const selected = form.ssl_mode === mode.id;
                  return (
                    <button
                      key={mode.id}
                      type="button"
                      disabled={!canManage || saving}
                      onClick={() => setForm((f) => ({ ...f, ssl_mode: mode.id }))}
                      className={`rounded-lg border p-3 text-left transition-colors ${
                        selected
                          ? "border-primary bg-primary/10 text-foreground"
                          : "border-border bg-card text-muted-foreground hover:bg-muted/40 hover:text-foreground"
                      }`}
                    >
                      <p className="text-xs font-semibold text-foreground">{mode.title}</p>
                      <p className="mt-1 text-[11px] text-muted-foreground">{mode.desc}</p>
                    </button>
                  );
                })}
              </div>
            </div>

            {form.ssl_mode === "custom" ? (
              <div className="space-y-4 rounded-lg border p-4">
                <div className="space-y-1.5">
                  <Label htmlFor="ssl-cert-pem">Certificate (PEM / CRT)</Label>
                  <Textarea
                    id="ssl-cert-pem"
                    value={form.certificate_pem}
                    onChange={(e) => setForm((f) => ({ ...f, certificate_pem: e.target.value }))}
                    placeholder="-----BEGIN CERTIFICATE-----"
                    className="min-h-28 font-mono text-xs"
                    disabled={!canManage || saving}
                    required
                  />
                </div>
                <div className="space-y-1.5">
                  <Label htmlFor="ssl-key-pem">Private Key (PEM / KEY)</Label>
                  <Textarea
                    id="ssl-key-pem"
                    value={form.private_key_pem}
                    onChange={(e) => setForm((f) => ({ ...f, private_key_pem: e.target.value }))}
                    placeholder="-----BEGIN PRIVATE KEY-----"
                    className="min-h-28 font-mono text-xs"
                    disabled={!canManage || saving}
                    required
                  />
                </div>
                <div className="space-y-1.5">
                  <Label htmlFor="ssl-ca-pem">CA Bundle (optional)</Label>
                  <Textarea
                    id="ssl-ca-pem"
                    value={form.ca_bundle_pem}
                    onChange={(e) => setForm((f) => ({ ...f, ca_bundle_pem: e.target.value }))}
                    placeholder="-----BEGIN CERTIFICATE-----"
                    className="min-h-20 font-mono text-xs"
                    disabled={!canManage || saving}
                  />
                </div>
              </div>
            ) : null}

            <div className="flex items-center justify-end">
              <Button type="submit" disabled={!canManage || saving}>
                {saving ? <Loader2 className="size-4 animate-spin" /> : null}
                Apply Domain &amp; SSL
              </Button>
            </div>
          </form>
        )}
      </CardContent>
    </Card>
  );
}
