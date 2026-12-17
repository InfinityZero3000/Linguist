import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "@/lib/api";
import { VocabularyPage } from "./vocabulary-page";
import { ToastProvider } from "@/components/ui/toast";

const replace = vi.fn();
let currentSearchParams = new URLSearchParams();

vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace }),
  usePathname: () => "/vocabulary",
  useSearchParams: () => currentSearchParams,
}));

const sampleWord = {
  type: "vocabulary" as const,
  id: 1,
  word: "apple",
  meaning: "quả táo",
  definition: "A round fruit",
  pronunciation: "/ˈæpəl/",
  part_of_speech: "noun",
  is_bookmarked: false,
  topic: { id: 2, name: "Food" },
};

describe("VocabularyPage NoSQL search & suggest", () => {
  beforeEach(() => {
    vi.restoreAllMocks();
    replace.mockReset();
    currentSearchParams = new URLSearchParams();
    vi.spyOn(api, "catalogTopics").mockResolvedValue([{ id: 2, name: "Food" }]);
  });

  it("uses the search endpoint when a search query is active", async () => {
    currentSearchParams = new URLSearchParams("search=appl");
    const searchSpy = vi.spyOn(api, "vocabularySearch").mockResolvedValue({
      data: [sampleWord],
      meta: { total: 1, page: 1, limit: 24 },
    });
    const listSpy = vi.spyOn(api, "vocabulary");

    render(<VocabularyPage />, { wrapper: ToastProvider });

    expect(await screen.findByText("apple")).toBeInTheDocument();
    expect(searchSpy).toHaveBeenCalledWith({ q: "appl", page: 1, limit: 24, topicId: undefined });
    expect(listSpy).not.toHaveBeenCalled();
  });

  it("shows autocomplete suggestions when typing", async () => {
    vi.spyOn(api, "vocabulary").mockResolvedValue({
      data: [sampleWord],
      meta: { current_page: 1, last_page: 1, per_page: 24, total: 1 },
    });
    const suggestSpy = vi.spyOn(api, "vocabularySuggest").mockResolvedValue([
      { id: 1, word: "apple", meaning: "quả táo" },
      { id: 2, word: "application", meaning: "ứng dụng" },
    ]);

    render(<VocabularyPage />, { wrapper: ToastProvider });
    const input = await screen.findByPlaceholderText("Tìm theo từ tiếng Anh hoặc nghĩa");

    fireEvent.focus(input);
    fireEvent.change(input, { target: { value: "ap" } });

    await waitFor(() => expect(suggestSpy).toHaveBeenCalledWith("ap"));
    const listbox = await screen.findByRole("listbox", { name: "Gợi ý từ vựng" });
    expect(listbox).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: /application/ }));
    expect(replace).toHaveBeenCalledWith("/vocabulary?search=application");
  });
});
