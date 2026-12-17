"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { ApiError, auth } from "@/lib/api";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useToast, useToastState } from "@/components/ui/toast";
import { AuthLayout } from "./auth-layout";
import { SocialAuthButtons } from "./social-auth-buttons";

const OAUTH_ERROR_MESSAGES: Record<string, string> = {
  cancelled: "Bạn đã hủy đăng nhập với Google.",
  oauth_cancelled: "Bạn đã hủy đăng nhập với nhà cung cấp.",
  email_missing: "Không thể lấy email đã xác minh từ nhà cung cấp.",
  oauth_email_missing: "Không thể lấy email đã xác minh từ nhà cung cấp.",
  role_conflict: "Email này thuộc tài khoản quản trị hoặc giáo viên, không thể đăng nhập ở cổng học viên.",
  locked: "Tài khoản của bạn hiện đang bị khóa.",
  invalid_state: "Phiên đăng nhập đã hết hạn. Vui lòng thử lại.",
  provider_failed: "Đăng nhập với nhà cung cấp không thành công. Hãy thử lại.",
  session_failed: "Không thể xác nhận phiên đăng nhập. Vui lòng thử lại.",
  oauth_failed: "Đăng nhập với nhà cung cấp không thành công. Hãy thử lại.",
};

export function LoginPage() {
  const router = useRouter();
  const params = useSearchParams();
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [, setError] = useToastState("error");
  const { toast } = useToast();
  const [submitting, setSubmitting] = useState(false);
  const verified = params.get("verified") === "1";
  const oauthError = params.get("oauth_error") ?? params.get("error");
  const providerError = oauthError ? (OAUTH_ERROR_MESSAGES[oauthError] ?? "") : "";
  useEffect(() => { if (providerError) toast(providerError, "error"); }, [providerError, toast]);
  useEffect(() => { if (verified) toast("Email đã được xác minh. Bạn có thể đăng nhập.", "success"); }, [verified, toast]);

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    setError("");
    setSubmitting(true);

    try {
      await auth.login(email, password);
      router.replace("/");
      router.refresh();
    } catch (cause) {
      if (cause instanceof ApiError) {
        setError(
          cause.status === 422
            ? Object.values(cause.errors ?? {}).flat()[0] ?? cause.message
            : cause.status === 403
              ? "Please verify your email before signing in."
              : cause.status === 401
                ? "Email or password is incorrect."
                : cause.message
        );
      } else {
        setError("Could not reach the server. Please try again.");
      }
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <AuthLayout title="Đăng nhập Linguist" description="Tiếp tục hành trình học tiếng Anh của bạn.">
          <form onSubmit={submit} className="space-y-4">
            <div>
              <label htmlFor="email" className="mb-2 block text-sm font-bold">Email</label>
              <Input
                id="email"
                type="email"
                autoComplete="email"
                value={email}
                onChange={(event) => setEmail(event.target.value)}
                required
              />
            </div>
            <div>
              <label htmlFor="password" className="mb-2 block text-sm font-bold">Password</label>
              <Input
                id="password"
                type="password"
                autoComplete="current-password"
                value={password}
                onChange={(event) => setPassword(event.target.value)}
                required
              />
            </div>
            <Button type="submit" className="w-full" disabled={submitting}>
              {submitting ? "Signing in..." : "Sign in"}
            </Button>
          </form>
          <div className="mt-4 flex justify-between text-sm"><Link href="/register" className="font-bold text-primary hover:underline">Tạo tài khoản</Link><Link href="/forgot-password" className="font-bold text-primary hover:underline">Quên mật khẩu?</Link></div>
          <SocialAuthButtons />
    </AuthLayout>
  );
}
