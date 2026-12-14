import React from 'react';

// Visual marker for a project's scope: institutional building for global
// projects, avatar for personal ones.
const ProjectScopeIcon: React.FC<{ isGlobal: boolean; className?: string }> = ({ isGlobal, className = '' }) => {
  const label = isGlobal ? 'Proyecto global' : 'Proyecto personal';
  return (
    <span
      className={`material-symbols-outlined leading-none ${className}`}
      title={label}
      aria-label={label}
      role="img"
    >
      {isGlobal ? 'account_balance' : 'account_circle'}
    </span>
  );
};

export default ProjectScopeIcon;
