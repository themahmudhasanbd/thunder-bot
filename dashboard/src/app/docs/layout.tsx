import { PublicNavbar, PublicFooter } from "@/components/PublicNav";
import { DocsSidebar } from "./_sidebar";

export default function DocsLayout({ children }: { children: React.ReactNode }) {
  return (
    <div className="min-h-screen bg-white font-sans">
      <PublicNavbar />
      <div className="mx-auto max-w-6xl px-4 py-10 sm:px-6 lg:py-14">
        <div className="lg:grid lg:grid-cols-[220px_1fr] lg:gap-12">
          <aside className="mb-8 lg:mb-0">
            <div className="lg:sticky lg:top-24">
              <DocsSidebar />
            </div>
          </aside>
          <main className="min-w-0 docs-guide">{children}</main>
        </div>
      </div>
      <PublicFooter />
    </div>
  );
}
