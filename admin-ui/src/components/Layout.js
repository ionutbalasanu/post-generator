/**
 * Layout with nav tabs
 */
export default function Layout({ page, setPage, pages, children }) {
  return (
    <div>
      <nav className="pg-nav">
        {pages.map((p) => (
          <a
            key={p.id}
            href="#"
            className={page === p.id ? 'active' : ''}
            onClick={(e) => {
              e.preventDefault();
              setPage(p.id);
            }}
          >
            {p.label}
          </a>
        ))}
      </nav>
      {children}
    </div>
  );
}
