import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { LoginPage } from "./login-page";
import { auth } from "@/lib/api";
import { ToastProvider } from "@/components/ui/toast";

const replace = vi.fn();
const refresh = vi.fn();
let searchParamsString = "";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace, refresh }),
  useSearchParams: () => new URLSearchParams(searchParamsString)
}));
vi.mock("@/lib/api", async (importOriginal) => {
  const actual = await importOriginal<typeof import("@/lib/api")>();
  return { ...actual, auth: { ...actual.auth, login: vi.fn() } };
});

describe("learner login", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    searchParamsString = "";
    vi.unstubAllEnvs();
  });

  it("submits credentials and navigates on success", async () => {
    vi.mocked(auth.login).mockResolvedValue({ id: 1 } as never);
    render(<LoginPage />, { wrapper: ToastProvider });

    fireEvent.change(screen.getByLabelText("Email"), { target: { value: "learner@example.com" } });
    fireEvent.change(screen.getByLabelText("Password"), { target: { value: "password" } });
    fireEvent.click(screen.getByRole("button", { name: "Sign in" }));

    await waitFor(() => expect(auth.login).toHaveBeenCalledWith("learner@example.com", "password"));
    expect(replace).toHaveBeenCalledWith("/");
  });

  it("shows a transport error", async () => {
    vi.mocked(auth.login).mockRejectedValue(new Error("offline"));
    render(<LoginPage />, { wrapper: ToastProvider });
    fireEvent.change(screen.getByLabelText("Email"), { target: { value: "learner@example.com" } });
    fireEvent.change(screen.getByLabelText("Password"), { target: { value: "password" } });
    fireEvent.click(screen.getByRole("button", { name: "Sign in" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Could not reach the server");
  });

  it("renders Google login link when NEXT_PUBLIC_GOOGLE_AUTH_ENABLED is true", () => {
    vi.stubEnv("NEXT_PUBLIC_GOOGLE_AUTH_ENABLED", "true");
    render(<LoginPage />, { wrapper: ToastProvider });
    const googleLink = screen.getByRole("link", { name: "Tiếp tục với Google" });
    expect(googleLink).toHaveAttribute("href", "/auth/google");
  });

  it("displays oauth_error from callback redirect", () => {
    searchParamsString = "oauth_error=role_conflict";
    render(<LoginPage />, { wrapper: ToastProvider });
    expect(screen.getByRole("alert")).toHaveTextContent("không thể đăng nhập ở cổng học viên");
  });
});
