/**
 * fix(ui)/#50 – Select: label association + listbox ARIA semantics.
 *
 * Trigger visible cho người dùng thao tác là <button>, không phải <select> ẩn.
 * Trước đây id/aria-label chỉ gắn vào <select aria-hidden>, khiến <label htmlFor>
 * không trỏ tới control mà screen reader/keyboard thực sự dùng. Test này khoá lại
 * hành vi: id/aria-label phải nằm trên trigger, dropdown phải có role=listbox/option,
 * và Escape phải đóng dropdown + trả focus về trigger.
 */
import { fireEvent, render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { Select } from "./select";

describe("Select – label association", () => {
  it("label htmlFor trỏ đúng tới trigger có thể focus (không phải select ẩn)", () => {
    render(
      <>
        <label htmlFor="course">Khóa học</label>
        <Select id="course" value="" onChange={vi.fn()}>
          <option value="">Chọn khóa học</option>
          <option value="1">English 101</option>
        </Select>
      </>
    );

    const control = screen.getByLabelText("Khóa học");
    expect(control.tagName).toBe("BUTTON");
  });

  it("aria-label gắn vào trigger khi không có label riêng", () => {
    render(
      <Select aria-label="Filter alerts" value="all" onChange={vi.fn()}>
        <option value="all">Tất cả</option>
      </Select>
    );
    expect(screen.getByRole("button", { name: "Filter alerts" })).toBeInTheDocument();
  });
});

describe("Select – listbox semantics", () => {
  it("mở dropdown lộ ra role=listbox và role=option với aria-selected đúng", () => {
    render(
      <Select aria-label="Chọn cấp độ" value="b" onChange={vi.fn()}>
        <option value="a">A</option>
        <option value="b">B</option>
      </Select>
    );

    const trigger = screen.getByRole("button", { name: "Chọn cấp độ" });
    expect(trigger).toHaveAttribute("aria-expanded", "false");

    fireEvent.click(trigger);

    expect(trigger).toHaveAttribute("aria-expanded", "true");
    expect(screen.getByRole("listbox")).toBeInTheDocument();
    const options = screen.getAllByRole("option");
    expect(options).toHaveLength(2);
    expect(screen.getByRole("option", { name: "B" })).toHaveAttribute("aria-selected", "true");
    expect(screen.getByRole("option", { name: "A" })).toHaveAttribute("aria-selected", "false");
  });

  it("Escape đóng dropdown và trả focus về trigger", () => {
    render(
      <Select aria-label="Chọn cấp độ" value="a" onChange={vi.fn()}>
        <option value="a">A</option>
        <option value="b">B</option>
      </Select>
    );

    const trigger = screen.getByRole("button", { name: "Chọn cấp độ" });
    fireEvent.click(trigger);
    expect(screen.getByRole("listbox")).toBeInTheDocument();

    fireEvent.keyDown(screen.getByRole("listbox"), { key: "Escape" });

    expect(screen.queryByRole("listbox")).not.toBeInTheDocument();
    expect(trigger).toHaveFocus();
  });

  it("chọn option gọi onChange với value tương ứng", () => {
    const onChange = vi.fn();
    render(
      <Select aria-label="Chọn cấp độ" value="a" onChange={onChange}>
        <option value="a">A</option>
        <option value="b">B</option>
      </Select>
    );

    fireEvent.click(screen.getByRole("button", { name: "Chọn cấp độ" }));
    fireEvent.click(screen.getByRole("option", { name: "B" }));

    expect(onChange).toHaveBeenCalledWith(expect.objectContaining({ target: expect.objectContaining({ value: "b" }) }));
  });
});
