import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { ResetPasswordPage } from "./reset-password-page";
import { ApiError, auth } from "@/lib/api";
import { ToastProvider } from "@/components/ui/toast";

const replace = vi.fn();
let query = "";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace }),
  useSearchParams: () => new URLSearchParams(query)
}));

vi.mock("./auth-layout", () => ({
  AuthLayout: ({ children }: { children: React.ReactNode }) => <>{children}</>
}));

vi.mock("@/lib/api", async (importOriginal) => {
  const mod = await importOriginal<typeof import("@/lib/api")>();
  return {
    ...mod,
    auth: {
      ...mod.auth,
      resetPassword: vi.fn()
    }
  };
});

function fill() {
  fireEvent.change(screen.getByLabelText("Mật khẩu mới"), { target: { value: "new-password" } });
  fireEvent.change(screen.getByLabelText("Xác nhận mật khẩu"), { target: { value: "new-password" } });
}

describe("ResetPasswordPage", () => {
  beforeEach(() => {
    query = "token=abc&email=a%40b.test";
    vi.clearAllMocks();
  });

  it("does not submit an incomplete link", () => {
    query = "";
    render(<ResetPasswordPage />, { wrapper: ToastProvider });
    screen.getByRole("alert");
    screen.getByRole("link", { name: "Quên mật khẩu" });
  });

  it("submits token and navigates to login", async () => {
    vi.mocked(auth.resetPassword).mockResolvedValue({ message: "ok" } as never);
    render(<ResetPasswordPage />, { wrapper: ToastProvider });
    fill();
    fireEvent.click(screen.getByRole("button", { name: "Đặt lại mật khẩu" }));
    await waitFor(() =>
      expect(auth.resetPassword).toHaveBeenCalledWith({
        token: "abc",
        email: "a@b.test",
        password: "new-password",
        password_confirmation: "new-password"
      })
    );
    expect(replace).toHaveBeenCalledWith("/login?reset=1");
  });

  it("shows ApiError field error and preserves passwords", async () => {
    vi.mocked(auth.resetPassword).mockImplementation(async () => {
      throw new ApiError(422, "Invalid", { password: ["Password is too short"] });
    });
    render(<ResetPasswordPage />, { wrapper: ToastProvider });
    fill();
    fireEvent.click(screen.getByRole("button", { name: "Đặt lại mật khẩu" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Password is too short");
    expect(screen.getByLabelText("Mật khẩu mới")).toHaveValue("new-password");
  });

  it("shows generic error fallback on non-ApiError and preserves passwords", async () => {
    vi.mocked(auth.resetPassword).mockImplementation(async () => {
      throw new Error("offline");
    });
    render(<ResetPasswordPage />, { wrapper: ToastProvider });
    fill();
    fireEvent.click(screen.getByRole("button", { name: "Đặt lại mật khẩu" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Không thể đặt lại");
    expect(screen.getByLabelText("Mật khẩu mới")).toHaveValue("new-password");
  });
});
