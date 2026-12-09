"use client";

import { useEffect, useRef, useState } from "react";
import { Check, Zap } from "lucide-react";

type Msg = { from: "customer" | "bot"; text: string };
type Scenario = { script: Msg[]; done: string };

const SCENARIOS: Scenario[] = [
  {
    script: [
      { from: "customer", text: "আসসালামু আলাইকুম, এই ঘড়িটার দাম কত?" },
      {
        from: "bot",
        text: "ওয়ালাইকুম আসসালাম! এই মডেলটির দাম ৳২,৪৯৯ — ক্যাশ অন ডেলিভারিতে সারা দেশে ডেলিভারি।",
      },
      { from: "customer", text: "Order korte chai. Address: House 12, Road 5, Dhanmondi" },
      {
        from: "bot",
        text: "Done! Your order #1042 is confirmed. Pay ৳২,৪৯৯ on delivery.",
      },
    ],
    done: "COD order created — no human touched this chat",
  },
  {
    script: [
      { from: "bot", text: "Rahim Uddin commented “pp” on your boosted post" },
      {
        from: "bot",
        text: "DM sent — this is our best-selling watch, ৳২,৪৯৯ with cash on delivery. Want me to place the order?",
      },
      { from: "customer", text: "Ha, order koren. 01700000000" },
      {
        from: "bot",
        text: "Done! Order #1043 confirmed.",
      },
    ],
    done: "Comment → DM in seconds — automatically",
  },
];

const TYPING_MS = 1050;
const READ_MS = 1450;
const HOLD_MS = 4000;

function TypingDots() {
  return (
    <div
      className="flex items-center gap-1 rounded-[10px] rounded-tr-[4px] bg-[#151515] px-[14px] py-[12px]"
      aria-label="Thunder Bot is typing"
    >
      {[0, 1, 2].map((i) => (
        <span
          key={i}
          className="typing-dot h-1.5 w-1.5 rounded-full bg-[#EDEDED]"
          style={{ animationDelay: `${i * 0.18}s` }}
        />
      ))}
    </div>
  );
}

/**
 * Looping two-scenario product demo: (1) COD order in chat, (2) comment-to-DM.
 * Static (first scenario, all messages visible) when reduced motion is preferred.
 */
export default function LandingChatDemo() {
  const [scenario, setScenario] = useState(0);
  const [visible, setVisible] = useState(0); // messages revealed so far
  const [typing, setTyping] = useState(false);
  const [done, setDone] = useState(false);
  const [reduced, setReduced] = useState(false);
  const timers = useRef<number[]>([]);

  useEffect(() => {
    if (window.matchMedia("(prefers-reduced-motion: reduce)").matches) {
      setReduced(true);
      return;
    }
    const later = (fn: () => void, ms: number) => {
      timers.current.push(window.setTimeout(fn, ms));
    };
    let s = 0;
    const play = () => {
      const script = SCENARIOS[s].script;
      setScenario(s);
      setVisible(0);
      setTyping(false);
      setDone(false);
      let t = 600;
      script.forEach((m, i) => {
        if (m.from === "bot") {
          later(() => setTyping(true), t);
          t += TYPING_MS;
          later(() => {
            setTyping(false);
            setVisible(i + 1);
          }, t);
        } else {
          later(() => setVisible(i + 1), t);
        }
        t += READ_MS;
      });
      later(() => setDone(true), t);
      later(() => {
        s = (s + 1) % SCENARIOS.length;
        play();
      }, t + HOLD_MS);
    };
    play();
    const stash = timers.current;
    return () => stash.forEach(clearTimeout);
  }, []);

  const script = SCENARIOS[scenario].script;
  const showAll = reduced || done;
  const shown = showAll ? script : script.slice(0, visible);

  return (
    <div className="relative">
      <div
        className="relative rounded-[10px] border border-[rgba(21,21,21,0.14)] bg-white p-[20px]"
        aria-label="Example conversation"
      >
        <div className="mb-[15px] flex items-center gap-[10px] border-b border-[rgba(21,21,21,0.08)] pb-[15px]">
          <span className="flex h-[35px] w-[35px] items-center justify-center rounded-[8px] bg-[#151515] text-[#EDEDED]">
            <Zap className="h-4 w-4" strokeWidth={2.5} aria-hidden />
          </span>
          <div className="leading-tight">
            <p className="text-[14px] font-medium text-[#151515]">Your Store</p>
            <p className="font-ed-mono mt-[3px] flex items-center gap-[6px] text-[11px] uppercase tracking-[0.06em] text-[rgba(21,21,21,0.68)]">
              <span className="h-[6px] w-[6px] rounded-full bg-[#151515]" aria-hidden />
              Thunder Bot is online
            </p>
          </div>
          <span className="font-ed-mono ml-auto rounded-full border border-[rgba(21,21,21,0.14)] px-[10px] py-[5px] text-[11px] text-[rgba(21,21,21,0.68)]">
            Messenger
          </span>
        </div>
        <div className="min-h-[248px] space-y-3 text-sm">
          {shown.map((m, i) =>
            m.from === "customer" ? (
              <div
                key={i}
                className="msg-in max-w-[85%] rounded-[10px] rounded-tl-[4px] bg-[rgba(21,21,21,0.08)] px-[14px] py-[10px] text-[#151515]"
              >
                {m.text}
              </div>
            ) : (
              <div
                key={i}
                className="msg-in ml-auto max-w-[85%] rounded-[10px] rounded-tr-[4px] bg-[#151515] px-[14px] py-[10px] text-[#EDEDED]"
              >
                {m.text}
              </div>
            ),
          )}
          {typing && !reduced && (
            <div className="ml-auto w-fit">
              <TypingDots />
            </div>
          )}
        </div>
        {(done || reduced) && (
          <div className="msg-in mt-[15px] flex items-center gap-[8px] rounded-[10px] border border-[rgba(21,21,21,0.14)] bg-[#EDEDED] px-[12px] py-[10px] text-[12px] font-medium text-[#151515]">
            <Check className="h-4 w-4 shrink-0" aria-hidden />
            {SCENARIOS[scenario].done}
          </div>
        )}
      </div>
    </div>
  );
}
