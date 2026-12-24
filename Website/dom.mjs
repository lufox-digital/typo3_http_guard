// SPDX-License-Identifier: MIT
// SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
/**
 * Creates an element. Children are nodes or plain values: a value always becomes a text node, so an
 * entered target or an imported scenario can never become markup. Empty children are left out.
 */
export function element(tag,attributes={},...children){
 const node=document.createElement(tag);
 for(const [name,value] of Object.entries(attributes)){
  if(value===true)node.setAttribute(name,'');
  else if(value!==false&&value!==null&&value!==undefined)node.setAttribute(name,String(value));
 }
 node.append(...children.flat().filter(child=>child!==null&&child!==undefined&&child!==false&&child!==''));
 return node;
}
