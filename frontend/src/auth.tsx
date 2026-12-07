import { createContext, useContext } from 'react';

export type Role = 'admin' | 'hr' | 'manager' | 'accountant' | 'employee';

export interface User {
  id: number;
  name: string;
  email: string;
  role: Role;
  employee_id: number | null;
  company: string;
  currency: string;
}

export const AuthContext = createContext<User | null>(null);

export function useUser() {
  const user = useContext(AuthContext)!;
  const isHr = user.role === 'admin' || user.role === 'hr';
  return { user, isHr, isLead: isHr || user.role === 'manager' };
}
