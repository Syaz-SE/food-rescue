import React from "react";
import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, fireEvent, waitFor, act } from "@testing-library/react";
import { MemoryRouter, Routes, Route } from "react-router-dom";

// Mock axios API client before importing components
const mockGet = vi.fn();
const mockPatch = vi.fn();
const mockPost = vi.fn();

vi.mock("../../resources/js/lib/api", () => ({
  API: "/api",
  api: {
    get: (...args) => mockGet(...args),
    patch: (...args) => mockPatch(...args),
    post: (...args) => mockPost(...args),
    interceptors: {
      request: { use: vi.fn(), eject: vi.fn() },
      response: { use: vi.fn(), eject: vi.fn() },
    },
  },
}));

vi.mock("sonner", () => ({
  toast: Object.assign(vi.fn(), {
    success: vi.fn(),
    error: vi.fn(),
  }),
  Toaster: () => null,
}));

let mockUser = { id: 42, name: "أمل", role: "beneficiary" };
vi.mock("../../resources/js/context/AuthContext", () => ({
  useAuth: () => ({
    user: mockUser,
    logout: vi.fn(),
  }),
}));

import { LangProvider } from "../../resources/js/context/LangContext";
import { NotificationProvider } from "../../resources/js/context/NotificationContext";
import NotificationBell from "../../resources/js/components/NotificationBell";
import { Protected } from "../../resources/js/components/Protected";
import ReceiptForm from "../../resources/js/components/ReceiptForm";
import Notifications from "../../resources/js/pages/Notifications";

function createFakeEchoHarness() {
  let notificationCallback = null;
  let statusCallback = null;
  let reconnectCallback = null;
  let subscribedChannel = null;
  const leave = vi.fn();
  const disconnect = vi.fn();

  const echoFactory = vi.fn((token, { onStatusChange, onReconnect } = {}) => {
    statusCallback = onStatusChange;
    reconnectCallback = onReconnect;
    onStatusChange?.("connected");
    return {
      private: vi.fn((channel) => {
        subscribedChannel = channel;
        return {
          subscribed: (cb) => cb(),
          notification: vi.fn((cb) => {
            notificationCallback = cb;
          }),
        };
      }),
      leave,
      disconnect,
    };
  });

  return {
    echoFactory,
    leave,
    disconnect,
    getChannel: () => subscribedChannel,
    emitNotification: (payload) => notificationCallback?.(payload),
    emitStatus: (status) => statusCallback?.(status),
    emitReconnect: () => reconnectCallback?.(),
  };
}

function makeSampleNotifications() {
  return [
    {
      id: "notif-1",
      type: "request_accepted",
      category: "request",
      title_ar: "تم قبول طلب الاستفادة وحجز الكمية",
      title_en: "Benefit Request Approved & Reserved",
      message_ar: "تم قبول طلب الاستفادة رقم #10.",
      message_en: "Your benefit request #10 was accepted.",
      action_url: "/my-requests",
      data: { type: "request_accepted", category: "request", action_url: "/my-requests" },
      read_at: null,
      created_at: new Date().toISOString(),
    },
    {
      id: "notif-2",
      type: "delivery_picked_up",
      category: "delivery",
      title_ar: "تم استلام الطعام من المتبرع",
      title_en: "Food Received from Donor",
      message_ar: "تم تأكيد استلام الطعام من المتبرع.",
      message_en: "Food pickup from donor confirmed.",
      action_url: "/my-requests",
      data: { type: "delivery_picked_up", category: "delivery", action_url: "/my-requests" },
      read_at: new Date().toISOString(),
      created_at: new Date(Date.now() - 3600_000).toISOString(),
    },
  ];
}

describe("IKRAM Real-Time Notification System (Frontend)", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    localStorage.clear();
    localStorage.setItem("token", "test-sanctum-token");
    localStorage.setItem("lang", "ar");
    mockUser = { id: 42, name: "أمل", role: "beneficiary" };
  });

  it("renders NotificationBell with unread badge, dropdown items, RTL direction, mark-as-read, navigation, and mark-all-read", async () => {
    const sample = makeSampleNotifications();
    mockGet.mockResolvedValue({
      data: {
        unread_count: 1,
        notifications: sample,
        current_page: 1,
        last_page: 1,
        total: 2,
      },
    });
    mockPatch.mockResolvedValue({ data: { ok: true, id: "notif-1", unread_count: 0, read_at: new Date().toISOString() } });
    mockPost.mockResolvedValue({ data: { ok: true, unread_count: 0 } });

    const harness = createFakeEchoHarness();

    render(
      <LangProvider>
        <NotificationProvider echoFactory={harness.echoFactory}>
          <MemoryRouter initialEntries={["/browse"]}>
            <NotificationBell />
            <Routes>
              <Route path="/browse" element={<div>Browse Screen</div>} />
              <Route path="/my-requests" element={<div data-testid="dest-requests">Requests Screen</div>} />
            </Routes>
          </MemoryRouter>
        </NotificationProvider>
      </LangProvider>
    );

    // RTL default verified
    expect(document.documentElement.getAttribute("dir")).toBe("rtl");
    expect(document.documentElement.getAttribute("lang")).toBe("ar");

    // Private channel subscribed strictly to current user
    expect(harness.getChannel()).toBe("App.Models.User.42");

    // Unread counter renders
    await waitFor(() => {
      expect(screen.getByTestId("notifications-badge")).toHaveTextContent("1");
    });

    // Open dropdown
    fireEvent.click(screen.getByTestId("nav-notifications"));
    expect(screen.getByTestId("notifications-dropdown")).toBeInTheDocument();
    expect(screen.getByTestId("notif-connection-live")).toBeInTheDocument();
    expect(screen.getByText("تم قبول طلب الاستفادة وحجز الكمية")).toBeInTheDocument();

    // Clicking unread notification marks as read and navigates to action_url
    fireEvent.click(screen.getByTestId("notification-notif-1"));
    await waitFor(() => {
      expect(mockPatch).toHaveBeenCalledWith("/notifications/notif-1/read");
      expect(screen.getByTestId("dest-requests")).toBeInTheDocument();
    });
    expect(screen.queryByTestId("notifications-badge")).not.toBeInTheDocument();
  });

  it("receives real-time Echo notifications immediately, deduplicates repeated IDs, and syncs on WebSocket reconnect", async () => {
    mockGet.mockResolvedValue({
      data: { unread_count: 0, notifications: [], current_page: 1, last_page: 1, total: 0 },
    });
    mockPost.mockResolvedValue({ data: { ok: true, unread_count: 0 } });

    const harness = createFakeEchoHarness();

    render(
      <LangProvider>
        <NotificationProvider echoFactory={harness.echoFactory}>
          <MemoryRouter>
            <NotificationBell />
          </MemoryRouter>
        </NotificationProvider>
      </LangProvider>
    );

    await waitFor(() => expect(mockGet).toHaveBeenCalledTimes(2));

    const liveEvent = {
      id: "rt-999",
      type: "delivery_receipt_otp_ready",
      category: "otp",
      title_ar: "رمز تأكيد الاستلام النهائي جاهز",
      title_en: "Final Delivery Receipt OTP Ready",
      message_ar: "اعرض الرمز للمتطوع عند وصول الطعام.",
      message_en: "Show your OTP to the volunteer.",
      action_url: "/my-requests",
      created_at: new Date().toISOString(),
    };

    // Broadcast arrives once -> unread count becomes 1 and pulse indicator appears
    act(() => {
      harness.emitNotification(liveEvent);
    });
    expect(screen.getByTestId("notifications-badge")).toHaveTextContent("1");
    expect(screen.getByTestId("notifications-pulse")).toBeInTheDocument();

    // Duplicate delivery of identical notification ID MUST be ignored
    act(() => {
      harness.emitNotification(liveEvent);
    });
    expect(screen.getByTestId("notifications-badge")).toHaveTextContent("1");

    // Open dropdown and click Mark All Read
    fireEvent.click(screen.getByTestId("nav-notifications"));
    expect(screen.getByText("رمز تأكيد الاستلام النهائي جاهز")).toBeInTheDocument();
    fireEvent.click(screen.getByTestId("notifications-mark-all"));
    await waitFor(() => {
      expect(mockPost).toHaveBeenCalledWith("/notifications/read-all");
      expect(screen.queryByTestId("notifications-badge")).not.toBeInTheDocument();
    });

    // Simulate WebSocket drop and reconnect -> triggers silent refresh from database
    const callsBeforeReconnect = mockGet.mock.calls.length;
    act(() => {
      harness.emitStatus("reconnecting");
    });
    expect(screen.getByTestId("notif-connection-reconnecting")).toBeInTheDocument();

    act(() => {
      harness.emitReconnect();
      harness.emitStatus("connected");
    });
    await waitFor(() => {
      expect(mockGet.mock.calls.length).toBeGreaterThan(callsBeforeReconnect);
    });
  });

  it("renders full Notifications history page with filtering, pagination, role-specific categories, and live updates", async () => {
    const sample = makeSampleNotifications();
    mockGet.mockImplementation((url, config) => {
      const page = config?.params?.page ?? 1;
      const filter = config?.params?.filter ?? "all";
      if (filter === "unread") {
        return Promise.resolve({
          data: { unread_count: 1, notifications: [sample[0]], current_page: 1, last_page: 1, total: 1 },
        });
      }
      return Promise.resolve({
        data: {
          unread_count: 1,
          notifications: page === 2 ? [sample[1]] : [sample[0]],
          current_page: page,
          last_page: 2,
          total: 2,
        },
      });
    });

    const harness = createFakeEchoHarness();

    render(
      <LangProvider>
        <NotificationProvider echoFactory={harness.echoFactory}>
          <MemoryRouter initialEntries={["/notifications"]}>
            <Notifications />
          </MemoryRouter>
        </NotificationProvider>
      </LangProvider>
    );

    await waitFor(() => {
      expect(screen.getByTestId("notif-history-list")).toBeInTheDocument();
    });

    // Beneficiary should NOT see admin-only category filter option
    const categorySelect = screen.getByTestId("notif-category-filter");
    expect(categorySelect.querySelector('option[value="admin"]')).toBeNull();

    // Pagination works
    expect(screen.getByTestId("notif-pagination")).toBeInTheDocument();
    fireEvent.click(screen.getByTestId("notif-next-page"));
    await waitFor(() => {
      expect(screen.getByTestId("notif-item-notif-2")).toBeInTheDocument();
    });

    // Filter by unread resets to page 1 and fetches unread only
    fireEvent.click(screen.getByTestId("notif-filter-unread"));
    await waitFor(() => {
      expect(screen.getByTestId("notif-item-notif-1")).toBeInTheDocument();
    });

    // Live Echo arrival inserts immediately into page 1 unread list without reload
    act(() => {
      harness.emitNotification({
        id: "rt-live-history",
        type: "delivery_completed",
        category: "delivery",
        title_ar: "اكتمل تسليم الطعام للمستفيد",
        message_ar: "تم تأكيد التسليم بنجاح.",
        action_url: "/my-requests",
        created_at: new Date().toISOString(),
      });
    });

    expect(screen.getByTestId("notif-item-rt-live-history")).toBeInTheDocument();
  });

  it("revalidates the active session on suspension without trusting delayed frames", async () => {
    mockGet.mockResolvedValue({ data: { notifications: [], unread_count: 0 } });
    const echo = createFakeEchoHarness();
    render(<LangProvider><NotificationProvider echoFactory={echo.echoFactory}>
      <MemoryRouter><NotificationBell /></MemoryRouter>
    </NotificationProvider></LangProvider>);
    await waitFor(() => expect(mockGet).toHaveBeenCalledTimes(2));
    await act(async () => echo.emitNotification({ id: "paused", data: { type: "account_suspended" } }));
    expect(mockGet).toHaveBeenCalledTimes(3);
    localStorage.removeItem("token");
    act(() => echo.emitNotification({ id: "late", data: { type: "account_suspended" } }));
    expect(mockGet).toHaveBeenCalledTimes(3);
  });

  it("discards late frames and old unread state when switching accounts", async () => {
    mockGet.mockResolvedValue({ data: { notifications: [], unread_count: 0 } });
    const first = createFakeEchoHarness();
    const second = createFakeEchoHarness();
    const view = (harness) => (
      <LangProvider><NotificationProvider echoFactory={harness.echoFactory}>
        <MemoryRouter><NotificationBell /></MemoryRouter>
      </NotificationProvider></LangProvider>
    );
    const { rerender } = render(view(first));
    await waitFor(() => expect(first.getChannel()).toBe("App.Models.User.42"));
    act(() => first.emitNotification(makeSampleNotifications()[0]));
    expect(screen.getByTestId("notifications-badge")).toHaveTextContent("1");
    mockUser = { id: 55, role: "volunteer" };
    rerender(view(second));
    await waitFor(() => expect(second.getChannel()).toBe("App.Models.User.55"));
    expect(first.leave).toHaveBeenCalledWith("App.Models.User.42");
    expect(first.disconnect).toHaveBeenCalled();
    act(() => first.emitNotification({ id: "late", title_en: "Previous user" }));
    expect(screen.queryByTestId("notifications-badge")).not.toBeInTheDocument();
    act(() => second.emitNotification({ id: "current", title_en: "Current user" }));
    expect(screen.getByTestId("notifications-badge")).toHaveTextContent("1");
  });

  it.each([
    [null, "login"],
    [{ role: "restaurant" }, "wrong role"],
    [{ role: "volunteer", needs_terms_acceptance: true }, "terms"],
    [{ role: "volunteer" }, "delivery"],
  ])("enforces protected routes for %j", (person, expected) => {
    mockUser = person;
    render(<MemoryRouter initialEntries={["/task"]}><Routes>
      <Route path="/task" element={<Protected roles={["volunteer"]}>delivery</Protected>} />
      <Route path="/" element="wrong role" />
      <Route path="/terms" element="terms" />
      <Route path="/login" element="login" />
    </Routes></MemoryRouter>);
    expect(screen.getByText(expected)).toBeInTheDocument();
  });

  it("prevents repeated submission while confirming a partial receipt", async () => {
    let finish;
    const save = vi.fn(() => new Promise((resolve) => { finish = resolve; }));
    render(<LangProvider><ReceiptForm action="Receive" onSave={save}
      benefit={{ unit: "meal", requested_quantity: 4, received_quantity: 1 }} /></LangProvider>);
    const field = screen.getByRole("spinbutton");
    fireEvent.change(field, { target: { value: "2" } });
    const button = screen.getByRole("button");
    fireEvent.click(button);
    fireEvent.click(button);
    expect(save).toHaveBeenCalledTimes(1);
    expect(save).toHaveBeenCalledWith({ received_quantity: "2", final: false });
    expect(button).toBeDisabled();
    await act(async () => finish());
    expect(button).toBeEnabled();
  });

  it("shows admin category filter exclusively for administrators", async () => {
    mockUser = { id: 1, name: "مدير النظام", role: "admin" };
    mockGet.mockResolvedValue({
      data: { unread_count: 0, notifications: [], current_page: 1, last_page: 1, total: 0 },
    });

    const harness = createFakeEchoHarness();

    render(
      <LangProvider>
        <NotificationProvider echoFactory={harness.echoFactory}>
          <MemoryRouter initialEntries={["/notifications"]}>
            <Notifications />
          </MemoryRouter>
        </NotificationProvider>
      </LangProvider>
    );

    await waitFor(() => {
      expect(screen.getByTestId("notif-category-filter")).toBeInTheDocument();
    });
    expect(screen.getByTestId("notif-category-filter").querySelector('option[value="admin"]')).not.toBeNull();
  });
});
